from __future__ import annotations

import fcntl
import json
import os
import socket
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from unittest.mock import patch
from pathlib import Path
from typing import Any

ROOT = Path(__file__).resolve().parents[2]
CONTROL = ROOT / "deploy/control"
sys.path.insert(0, str(CONTROL))

import client  # noqa: E402
import controller  # noqa: E402

COMMIT_A = "a" * 40
COMMIT_B = "b" * 40
APP_A = "ghcr.io/acme/barvel-app@sha256:" + "1" * 64
WEB_A = "ghcr.io/acme/barvel-web@sha256:" + "2" * 64


class FakeRunner:
    def __init__(self, log_path: Path | None = None) -> None:
        self.commands: list[list[str]] = []
        self.environments: list[dict[str, str]] = []
        self.fail_contains: str | None = None
        self.labels = {APP_A: COMMIT_A, WEB_A: COMMIT_A}
        self.log_path = log_path

    def refresh(self) -> None:
        if self.log_path is None or not self.log_path.exists():
            return
        records = [json.loads(line) for line in self.log_path.read_text(encoding="utf-8").splitlines()]
        self.commands = [record["argv"] for record in records]
        self.environments = [record["env"] for record in records]

    def __call__(self, argv: list[str], *, env: dict[str, str], timeout: int, **kwargs: Any) -> subprocess.CompletedProcess[str]:
        self.commands.append(argv)
        self.environments.append(dict(env))
        if self.log_path is not None:
            with self.log_path.open("a", encoding="utf-8") as log:
                log.write(json.dumps({"argv": argv, "env": env}) + "\n")
        if self.fail_contains and self.fail_contains in " ".join(argv):
            return subprocess.CompletedProcess(argv, 1, "", "injected failure")
        output = ""
        if "image inspect" in " ".join(argv):
            ref = argv[-1]
            output = self.labels.get(ref, "")
        elif "ps" in argv:
            output = "fake-container"
        elif "inspect" in argv:
            output = "healthy"
        elif "curl" in argv:
            output = "ok"
        return subprocess.CompletedProcess(argv, 0, output, "")


class DeployControllerTests(unittest.TestCase):
    def setUp(self) -> None:
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        self.config = {
            "app_repository": "ghcr.io/acme/barvel-app",
            "web_repository": "ghcr.io/acme/barvel-web",
            "compose_file": str(self.root / "compose.yml"),
            "compose_env": str(self.root / "compose.env"),
            "state_dir": str(self.root / "state"),
            "backup_hook": str(self.root / "backup"),
            "app_host": "barvel.example.test",
            "deploy_uid": os.getuid(),
            "health_attempts": 2,
            "health_interval": 0,
        }
        self.runner = FakeRunner(self.root / "commands.jsonl")
        self.service = controller.DeploymentController(self.config, runner=self.runner)
        self.socket_path = str(self.root / "service.sock")

    def tearDown(self) -> None:
        self.temp.cleanup()

    def request(self, args: list[str]) -> dict[str, Any]:
        program = "import json,sys; from client import execute; print(json.dumps(execute(sys.argv[1:-1], socket_path=sys.argv[-1])))"
        result = subprocess.run(
            [sys.executable, "-c", program, *args, self.socket_path],
            cwd=ROOT,
            env={**os.environ, "PYTHONPATH": str(CONTROL)},
            text=True,
            capture_output=True,
            check=False,
            timeout=5,
        )
        self.assertEqual(result.returncode, 0, msg=result.stderr)
        return json.loads(result.stdout)

    def serve(self) -> subprocess.Popen[str]:
        program = """import json,os,sys
sys.path.insert(0, sys.argv[3])
sys.path.insert(0, sys.argv[4])
import controller
from test_deploy import FakeRunner
config=json.loads(sys.argv[2])
spec=json.loads(sys.argv[5])
runner=FakeRunner(__import__('pathlib').Path(spec['log_path']))
runner.labels=spec['labels']
runner.fail_contains=spec['fail_contains']
controller.serve_once(sys.argv[1], controller.DeploymentController(config, runner=runner), {'deploy_uid': os.getuid()})
"""
        process = subprocess.Popen(
            [sys.executable, "-c", program, self.socket_path, json.dumps(self.config), str(CONTROL), str(ROOT / "tests/Infrastructure"), json.dumps({
                "labels": self.runner.labels,
                "fail_contains": self.runner.fail_contains,
                "log_path": str(self.runner.log_path),
            })],
            cwd=ROOT,
            env={**os.environ, "PYTHONPATH": f"{CONTROL}:{ROOT / 'tests/Infrastructure'}"},
            text=True,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
        )
        for _ in range(100):
            if Path(self.socket_path).exists():
                break
            if process.poll() is not None:
                self.fail(process.stderr.read() if process.stderr else "controller subprocess exited")
            time.sleep(0.005)
        return process

    def call(self, args: list[str]) -> dict[str, Any]:
        process = self.serve()
        response = self.request(args)
        _, stderr = process.communicate(timeout=5)
        self.assertEqual(process.returncode, 0, msg=stderr)
        self.runner.refresh()
        return response

    def raw_call(self, payload: bytes) -> dict[str, Any]:
        process = self.serve()
        with socket.socket(socket.AF_UNIX) as peer:
            peer.connect(self.socket_path)
            peer.sendall(payload)
            response = bytearray()
            while not response.endswith(b"\n"):
                response.extend(peer.recv(4096))
        _, stderr = process.communicate(timeout=5)
        self.assertEqual(process.returncode, 0, msg=stderr)
        self.runner.refresh()
        return json.loads(response)

    def test_deploy_retains_three_distinct_releases_and_rollback_does_not_migrate(self) -> None:
        for index, commit in enumerate((COMMIT_A, COMMIT_B, "c" * 40)):
            self.runner.labels["ghcr.io/acme/barvel-app@sha256:" + str(index) * 64] = commit
            self.runner.labels["ghcr.io/acme/barvel-web@sha256:" + str(index + 4) * 64] = commit
            response = self.call(["deploy", commit,
                "ghcr.io/acme/barvel-app@sha256:" + str(index) * 64,
                "ghcr.io/acme/barvel-web@sha256:" + str(index + 4) * 64])
            self.assertTrue(response["ok"], response)
        manifest = json.loads((self.root / "state/current.json").read_text())
        self.assertEqual(manifest["commit"], "c" * 40)
        self.assertEqual(set(manifest), {"commit", "app_image", "web_image"})
        history = json.loads((self.root / "state/releases.json").read_text())
        self.assertEqual(len(history), 3)
        migration_count = sum("migrate" in " ".join(command) for command in self.runner.commands)
        self.runner.labels[APP_A] = COMMIT_A
        self.runner.labels[WEB_A] = COMMIT_A
        rollback = self.call(["rollback", COMMIT_A])
        self.assertTrue(rollback["ok"], rollback)
        rolled_back = json.loads((self.root / "state/current.json").read_text())
        self.assertEqual(rolled_back["commit"], COMMIT_A)
        self.runner.commands.clear()
        self.runner.environments.clear()
        self.assertEqual(self.service.reload_configuration()["current"], rolled_back)
        self.assertTrue(all(env["BARVEL_RELEASE_APP_IMAGE"] == rolled_back["app_image"] for env in self.runner.environments))
        self.assertTrue(all(env["BARVEL_RELEASE_WEB_IMAGE"] == rolled_back["web_image"] for env in self.runner.environments))
        self.runner.refresh()
        self.assertEqual(migration_count, sum("migrate" in " ".join(command) for command in self.runner.commands))

    def test_invalid_grammar_and_untrusted_fields_are_rejected_without_mutation(self) -> None:
        for args in (
            ["status", "extra"], ["deploy", "tag", APP_A, WEB_A],
            ["deploy", "../tmp/pwn", APP_A, WEB_A],
            ["deploy", COMMIT_A, "ghcr.io/acme/barvel-app:latest", WEB_A],
            ["deploy", COMMIT_A, APP_A, WEB_A + ";touch /tmp/pwn"],
            ["rollback", "f" * 40],
        ):
            before = len(self.runner.commands)
            action = args[0]
            payload = {"action": action}
            if action == "status" and len(args) > 1:
                payload["unexpected"] = args[1]
            if action == "deploy" and len(args) == 4:
                payload.update({"commit": args[1], "app_image": args[2], "web_image": args[3]})
            elif action == "rollback" and len(args) == 2:
                payload["commit"] = args[1]
            response = self.raw_call(json.dumps(payload).encode() + b"\n")
            self.assertFalse(response["ok"], args)
            self.assertEqual(len(self.runner.commands), before, args)
        self.assertFalse((self.root / "state/current.json").exists())

    def test_extra_json_keys_and_malformed_json_are_rejected(self) -> None:
        for payload in (b'{"action":"status","path":"/tmp/x"}\n', b"{broken\n"):
            process = self.serve()
            with socket.socket(socket.AF_UNIX) as peer:
                peer.connect(self.socket_path)
                peer.sendall(payload)
                result = peer.recv(4096)
            _, stderr = process.communicate(timeout=5)
            self.assertEqual(process.returncode, 0, msg=stderr)
            self.runner.refresh()
            self.assertIn(b'"ok":false', result)
        self.assertEqual(self.runner.commands, [])

    def test_backup_failure_and_migration_failure_preserve_previous_manifest_and_maintenance(self) -> None:
        self.runner.labels[APP_A] = COMMIT_A
        self.runner.labels[WEB_A] = COMMIT_A
        self.assertTrue(self.call(["deploy", COMMIT_A, APP_A, WEB_A])["ok"])
        previous = (self.root / "state/current.json").read_bytes()
        self.runner.labels["ghcr.io/acme/barvel-app@sha256:" + "3" * 64] = COMMIT_B
        self.runner.labels["ghcr.io/acme/barvel-web@sha256:" + "4" * 64] = COMMIT_B
        self.runner.fail_contains = str(self.root / "backup")
        failed_backup = self.call(["deploy", COMMIT_B,
            "ghcr.io/acme/barvel-app@sha256:" + "3" * 64,
            "ghcr.io/acme/barvel-web@sha256:" + "4" * 64])
        self.assertFalse(failed_backup["ok"])
        self.assertEqual((self.root / "state/current.json").read_bytes(), previous)
        self.assertTrue((self.root / "state/release-transition.json").exists())
        self.runner.fail_contains = None
        self.assertTrue(self.call(["rollback", COMMIT_A])["ok"])
        self.assertFalse((self.root / "state/release-transition.json").exists())
        self.runner.labels["ghcr.io/acme/barvel-app@sha256:" + "3" * 64] = COMMIT_B
        self.runner.labels["ghcr.io/acme/barvel-web@sha256:" + "4" * 64] = COMMIT_B
        self.runner.fail_contains = "migrate"
        failed_migration = self.call(["deploy", COMMIT_B,
            "ghcr.io/acme/barvel-app@sha256:" + "3" * 64,
            "ghcr.io/acme/barvel-web@sha256:" + "4" * 64])
        self.assertFalse(failed_migration["ok"])
        self.assertIn("migrate --force", failed_migration["error"])
        self.assertTrue((self.root / "state/release-transition.json").exists())
        self.assertEqual((self.root / "state/current.json").read_bytes(), previous)
        self.assertTrue(any("artisan down" in " ".join(c) for c in self.runner.commands))
        self.assertTrue(any("artisan up" in " ".join(c) for c in self.runner.commands))

    def test_first_deploy_never_stops_or_recreates_postgres(self) -> None:
        response = self.call(["deploy", COMMIT_A, APP_A, WEB_A])
        self.assertTrue(response["ok"], response)
        commands = [" ".join(command) for command in self.runner.commands]
        self.assertFalse(any("stop" in command and "postgres" in command for command in commands))
        self.assertFalse(any("--force-recreate" in command and "postgres" in command for command in commands))
        self.assertTrue(any("run --rm --no-deps artisan artisan migrate" in command for command in commands))
        self.assertTrue(all(environment["DOCKER_CONFIG"] == "/opt/apps/barvel/secrets/docker" for environment in self.runner.environments))
        self.assertNotIn("SSH_ORIGINAL_COMMAND", self.runner.environments[0])
        backup_environment = next(environment for environment in self.runner.environments if "BARVEL_OPERATION_LOCK_HELD" in environment)
        self.assertEqual(backup_environment["BACKUP_REASON"], "predeploy")
        self.assertEqual(backup_environment["BARVEL_OPERATION_LOCK_HELD"], "1")
        self.assertEqual(backup_environment["BARVEL_RELEASE_APP_IMAGE"], APP_A)

    def test_reload_recreates_only_the_runtime_with_the_active_pair(self) -> None:
        self.assertTrue(self.call(["deploy", COMMIT_A, APP_A, WEB_A])["ok"])
        app_b = APP_A.split("@")[0] + "@sha256:" + "3" * 64
        web_b = WEB_A.split("@")[0] + "@sha256:" + "4" * 64
        self.runner.labels.update({app_b: COMMIT_B, web_b: COMMIT_B})
        self.assertTrue(self.call(["deploy", COMMIT_B, app_b, web_b])["ok"])
        backup_envs = [env for env in self.runner.environments if env.get("BARVEL_OPERATION_LOCK_HELD") == "1"]
        self.assertEqual(backup_envs[-1]["BARVEL_RELEASE_APP_IMAGE"], APP_A)
        self.assertEqual(backup_envs[-1]["BARVEL_RELEASE_WEB_IMAGE"], WEB_A)

        legacy = f"BARVEL_APP_IMAGE={APP_A}\nBARVEL_WEB_IMAGE={WEB_A}\n"
        Path(self.config["compose_env"]).write_text(legacy)
        paths = [self.root / "state" / name for name in ("current.json", "releases.json")]
        prior = [path.read_bytes() for path in paths]
        self.runner.commands.clear()
        self.runner.environments.clear()

        result = self.service.reload_configuration()
        self.assertEqual(result["current"], {"commit": COMMIT_B, "app_image": app_b, "web_image": web_b})
        self.assertEqual(self.runner.commands[0][-2:], ["config", "--quiet"])
        recreations = [command for command in self.runner.commands if "--force-recreate" in command]
        self.assertEqual([command[-4:] for command in recreations], [["app", "web", "worker", "scheduler"]])
        self.assertTrue(all(env["BARVEL_RELEASE_APP_IMAGE"] == app_b for env in self.runner.environments))
        self.assertTrue(all(env["BARVEL_RELEASE_WEB_IMAGE"] == web_b for env in self.runner.environments))
        self.assertFalse(any("migrate" in command or "postgres" in command for command in self.runner.commands))
        self.assertEqual([path.read_bytes() for path in paths], prior)
        self.assertEqual(Path(self.config["compose_env"]).read_text(), legacy)

    def test_local_reload_is_root_only_and_does_not_change_socket_grammar(self) -> None:
        with patch.object(sys, "argv", ["controller.py", "reload"]), patch.object(controller.os, "geteuid", return_value=10001), patch.object(controller, "load_config") as load, patch("sys.stderr") as stderr:
            self.assertEqual(controller.main(), 1)
            self.assertIn("root only", "".join(call.args[0] for call in stderr.write.call_args_list))
            load.assert_not_called()
        with self.assertRaisesRegex(ValueError, "unsupported action"):
            controller.parse_request(b'{"action":"reload"}\n')

    def test_reload_takes_the_shared_operation_lock(self) -> None:
        self.assertTrue(self.call(["deploy", COMMIT_A, APP_A, WEB_A])["ok"])
        original = fcntl.flock
        with patch.object(fcntl, "flock", wraps=original) as acquire:
            self.service.reload_configuration()
        acquire.assert_called_once()
        self.assertEqual(acquire.call_args.args[1], fcntl.LOCK_EX)

    def test_reload_refuses_missing_active_release_or_pending_transition(self) -> None:
        with self.assertRaisesRegex(ValueError, "no active release"):
            self.service.reload_configuration()
        self.assertEqual(self.runner.commands, [])
        self.assertTrue(self.call(["deploy", COMMIT_A, APP_A, WEB_A])["ok"])
        marker = self.root / "state/release-transition.json"
        marker.write_text("{}")
        self.runner.commands.clear()
        with self.assertRaisesRegex(RuntimeError, "release transition incomplete"):
            self.service.reload_configuration()
        self.assertEqual(self.runner.commands, [])
        self.assertEqual(marker.read_text(), "{}")

    def test_partial_recreation_failure_leaves_maintenance_and_can_retry_the_same_release(self) -> None:
        self.assertTrue(self.call(["deploy", COMMIT_A, APP_A, WEB_A])["ok"])
        current = self.root / "state/current.json"
        history = self.root / "state/releases.json"
        before = (current.read_bytes(), history.read_bytes())
        app_env = self.root / "app.env"
        app_env.write_text("APP_NAME=fixture-only\n")
        app_env.chmod(0o640)
        self.runner.commands.clear()
        self.runner.fail_contains = "--force-recreate"

        with self.assertRaisesRegex(RuntimeError, "maintenance remains active.*rerun reload"):
            self.service.reload_configuration()
        self.assertEqual(self.runner.commands[-1][-3:], ["artisan", "artisan", "down"])
        self.assertFalse(any(command[-2:] == ["artisan", "up"] for command in self.runner.commands))
        self.assertEqual((current.read_bytes(), history.read_bytes()), before)
        self.assertEqual(app_env.read_text(), "APP_NAME=fixture-only\n")
        self.assertEqual(app_env.stat().st_mode & 0o777, 0o640)

        self.runner.fail_contains = None
        self.assertEqual(self.service.reload_configuration()["current"]["commit"], COMMIT_A)
        self.assertEqual((current.read_bytes(), history.read_bytes()), before)
        self.assertFalse(any("migrate" in command or "postgres" in command for command in self.runner.commands))

    def test_failed_reload_requests_maintenance_again_and_preserves_release(self) -> None:
        self.assertTrue(self.call(["deploy", COMMIT_A, APP_A, WEB_A])["ok"])
        current = self.root / "state/current.json"
        before = current.read_bytes()
        self.runner.commands.clear()
        self.runner.fail_contains = "https://barvel.example.test/login"
        with self.assertRaisesRegex(RuntimeError, "maintenance remains active.*rerun reload"):
            self.service.reload_configuration()
        self.assertEqual(self.runner.commands[-1][-3:], ["artisan", "artisan", "down"])
        self.assertEqual(current.read_bytes(), before)

    def test_mismatched_oci_revision_labels_fail_before_maintenance(self) -> None:
        self.runner.labels[APP_A] = COMMIT_B
        self.runner.labels[WEB_A] = COMMIT_B

        response = self.call(["deploy", COMMIT_A, APP_A, WEB_A])

        self.assertFalse(response["ok"])
        self.assertFalse(any("artisan down" in " ".join(command) for command in self.runner.commands))
        self.assertFalse((self.root / "state/current.json").exists())

    def test_status_has_no_side_effects_and_same_commit_different_digests_is_rejected(self) -> None:
        self.assertTrue(self.call(["deploy", COMMIT_A, APP_A, WEB_A])["ok"])
        count = len(self.runner.commands)
        self.assertTrue(self.call(["status"])["ok"])
        self.assertEqual(len(self.runner.commands), count)
        different_app = "ghcr.io/acme/barvel-app@sha256:" + "5" * 64
        different_web = "ghcr.io/acme/barvel-web@sha256:" + "6" * 64
        self.runner.labels[different_app] = COMMIT_A
        self.runner.labels[different_web] = COMMIT_A
        response = self.call(["deploy", COMMIT_A, different_app, different_web])
        self.assertFalse(response["ok"])
        self.assertEqual(len(self.runner.commands), count)

    def test_concurrent_deploy_waits_for_the_shared_operation_lock(self) -> None:
        self.service.state_dir.mkdir()
        with self.service.lock_path.open("a") as lock:
            fcntl.flock(lock.fileno(), fcntl.LOCK_EX)
            outcome: list[dict[str, Any]] = []
            thread = threading.Thread(target=lambda: outcome.append(self.service.handle({
                "action": "deploy", "commit": COMMIT_A, "app_image": APP_A, "web_image": WEB_A,
            })))
            thread.start()
            time.sleep(0.05)
            self.assertTrue(thread.is_alive())
            fcntl.flock(lock.fileno(), fcntl.LOCK_UN)
            thread.join(timeout=5)
        self.assertFalse(thread.is_alive())
        self.assertTrue(outcome[0]["message"] == "deployment completed")


class ClientBoundaryTests(unittest.TestCase):
    def test_client_rejects_shell_and_path_arguments_before_connecting(self) -> None:
        for args in (["deploy", "a" * 40, "x;id", WEB_A], ["deploy", "../x", APP_A, WEB_A], ["status", "--config"]):
            with self.assertRaises((ValueError, SystemExit)):
                client.parse_command(args)


if __name__ == "__main__":
    unittest.main()
