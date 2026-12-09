from __future__ import annotations

import contextlib
import fcntl
import io
import json
import os
import subprocess
import sys
import tempfile
import threading
import unittest
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from typing import BinaryIO
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
BACKUP = ROOT / "deploy/backup"
sys.path.insert(0, str(BACKUP))
sys.path.insert(0, str(ROOT / "deploy/control"))

import backup  # noqa: E402
import controller  # noqa: E402

APP_IMAGE = "ghcr.io/acme/barvel-app@sha256:" + "a" * 64
WEB_IMAGE = "ghcr.io/acme/barvel-web@sha256:" + "b" * 64


class FakeRunner:
    def __init__(self) -> None:
        self.commands: list[list[str]] = []
        self.fail: str | None = None
        self.stdout: list[str] = []
        self.environments: list[dict[str, str]] = []

    def __call__(
        self,
        argv: list[str],
        *,
        stdout: BinaryIO | None = None,
        env: dict[str, str] | None = None,
        timeout: int,
    ) -> subprocess.CompletedProcess[bytes]:
        self.commands.append(argv)
        self.environments.append(env or {})
        if self.fail and self.fail in " ".join(argv):
            return subprocess.CompletedProcess(argv, 1, b"", b"injected failure")
        if stdout is not None:
            stdout.write(b"fake encrypted-input-data")
            self.stdout.append(str(getattr(stdout, "name", "")))
        return subprocess.CompletedProcess(argv, 0, b"snapshot-id", b"")


class BackupTests(unittest.TestCase):
    def setUp(self) -> None:
        self.temp = tempfile.TemporaryDirectory()
        self.root = Path(self.temp.name)
        self.stage_root = self.root / "backups"
        self.stage_root.mkdir(mode=0o700)
        self.env_file = self.root / "restic.env"
        self.env_file.write_text(
            f"RESTIC_REPOSITORY=s3:https://backup.invalid/barvel\nRESTIC_PASSWORD_FILE={self.root}/password\n"
        )
        (self.root / "password").write_text("not-a-real-secret")
        (self.root / "password").chmod(0o600)
        self.env_file.chmod(0o600)
        self.lock_path = self.root / "state/operation.lock"
        self.lock_path.parent.mkdir(mode=0o700)
        self.manifest_file = self.lock_path.with_name("current.json")
        self.manifest_file.write_text(json.dumps({"commit": "c" * 40, "app_image": APP_IMAGE, "web_image": WEB_IMAGE}))
        self.config_file = self.root / "backup.json"
        self.compose_file = self.root / "compose.production.yml"
        self.compose_env = self.root / "compose.env"
        self.compose_file.touch()
        self.compose_env.touch()
        self.config_file.write_text(json.dumps({
            "provider_configured": True,
            "restic_env_file": str(self.env_file),
            "staging_dir": str(self.stage_root),
            "operation_lock": str(self.lock_path),
            "compose_file": str(self.compose_file),
            "compose_env": str(self.compose_env),
            "database_user": "barvel",
            "database_name": "barvel",
            "app_volume": "barvel_app_storage",
        }))
        self.uid = os.getuid()
        self.runner = FakeRunner()
        self.service = backup.BackupService(
            self.config_file, runner=self.runner, manifest_path=self.manifest_file,
            trusted_root=self.root, expected_uid=self.uid,
        )

    def tearDown(self) -> None:
        self.temp.cleanup()

    def test_dump_failure_stops_before_restic_upload(self) -> None:
        self.runner.fail = "pg_dump"
        result = self.service.run({}, lock_timeout=0)
        self.assertNotEqual(result, 0)
        self.assertFalse(any("restic" in " ".join(command) for command in self.runner.commands))

    def test_unconfigured_provider_fails_before_creating_stage_or_running_data_commands(self) -> None:
        self.config_file.write_text(self.config_file.read_text().replace('"provider_configured": true', '"provider_configured": false'))
        result = backup.BackupService(
            self.config_file, runner=self.runner, trusted_root=self.root, expected_uid=self.uid,
            manifest_path=self.manifest_file,
        ).run({}, lock_timeout=0)
        self.assertNotEqual(result, 0)
        self.assertEqual(list(self.stage_root.iterdir()), [])
        self.assertEqual(self.runner.commands, [])

    def test_unsafe_configuration_is_rejected_before_commands_or_staging(self) -> None:
        self.config_file.chmod(0o666)
        result = self.service.run({}, lock_timeout=0)
        self.assertNotEqual(result, 0)
        self.assertEqual(self.runner.commands, [])
        self.assertEqual(list(self.stage_root.iterdir()), [])

    def test_unsafe_configuration_parent_is_rejected_before_commands_or_staging(self) -> None:
        self.root.chmod(0o777)
        result = self.service.run({}, lock_timeout=0)
        self.assertNotEqual(result, 0)
        self.assertEqual(self.runner.commands, [])
        self.assertEqual(list(self.stage_root.iterdir()), [])

    def test_unsafe_secret_and_manifest_files_are_rejected_before_commands(self) -> None:
        for path in (self.compose_file, self.compose_env, self.env_file, self.root / "password", self.manifest_file):
            with self.subTest(path=path.name):
                original_mode = path.stat().st_mode & 0o777
                path.chmod(0o666)
                result = self.service.run({}, lock_timeout=0)
                path.chmod(original_mode)
                self.assertNotEqual(result, 0)
                self.assertEqual(self.runner.commands, [])
                self.assertEqual(list(self.stage_root.iterdir()), [])

    def test_upload_failure_is_nonzero_and_retains_private_stage(self) -> None:
        self.runner.fail = "restic backup"
        result = self.service.run({}, lock_timeout=0)
        self.assertNotEqual(result, 0)
        self.assertEqual(len(list(self.stage_root.iterdir())), 1)
        self.assertEqual(next(self.stage_root.iterdir()).stat().st_mode & 0o777, 0o700)

    def test_success_uploads_both_archives_and_cleans_plaintext_without_secret_output(self) -> None:
        result = self.service.run({}, lock_timeout=0)
        self.assertEqual(result, 0)
        self.assertTrue(any("pg_dump" in " ".join(command) for command in self.runner.commands))
        self.assertTrue(any("barvel_app_storage" in " ".join(command) and "tar" in command for command in self.runner.commands))
        self.assertTrue(any("restic backup" in " ".join(command) for command in self.runner.commands))
        self.assertTrue(any("restic check" in " ".join(command) for command in self.runner.commands))
        retention = next(command for command in self.runner.commands if "forget" in command)
        self.assertIn("--group-by", retention)
        self.assertIn("host,tags", retention)
        self.assertIn("--keep-within", retention)
        self.assertIn("24h", retention)
        self.assertIn("--keep-daily", retention)
        self.assertIn("7", retention)
        self.assertIn("--keep-weekly", retention)
        self.assertIn("4", retention)
        self.assertIn("--keep-monthly", retention)
        self.assertIn("3", retention)
        self.assertEqual(list(self.stage_root.iterdir()), [])
        self.assertNotIn("not-a-real-secret", " ".join(self.runner.environments[2].values()))

    def test_periodic_backup_fails_when_shared_operation_lock_is_held(self) -> None:
        self.lock_path.parent.mkdir(exist_ok=True)
        with self.lock_path.open("w") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            self.manifest_file.unlink()
            with contextlib.redirect_stderr(io.StringIO()) as stderr:
                self.assertEqual(self.service.run({}, lock_timeout=0), 1)
            self.assertIn("lock", stderr.getvalue().lower())
            self.assertNotIn("manifest", stderr.getvalue().lower())
        self.assertEqual(self.runner.commands, [])

    def test_predeploy_hook_uses_existing_lock_without_deadlock(self) -> None:
        env = {
            "BARVEL_OPERATION_LOCK_HELD": "1",
            "BARVEL_RELEASE_APP_IMAGE": APP_IMAGE,
            "BARVEL_RELEASE_WEB_IMAGE": WEB_IMAGE,
            "BACKUP_REASON": "predeploy",
        }
        self.assertEqual(self.service.run(env, lock_timeout=0), 0)

    def test_deploy_serializes_reload_and_periodic_backup_but_allows_its_predeploy_hook(self) -> None:
        commit = "d" * 40
        app = APP_IMAGE.split("@")[0] + "@sha256:" + "d" * 64
        web = WEB_IMAGE.split("@")[0] + "@sha256:" + "e" * 64
        config = {
            "app_repository": app.split("@")[0], "web_repository": web.split("@")[0],
            "compose_file": str(self.compose_file), "compose_env": str(self.compose_env),
            "state_dir": str(self.lock_path.parent), "backup_hook": str(self.root / "backup"),
            "app_host": "barvel.example.test", "deploy_uid": self.uid,
            "health_attempts": 1, "health_interval": 0,
        }
        migrating = threading.Event()
        resume = threading.Event()
        reload_lock_attempt = threading.Event()
        reload_images: list[tuple[str, str]] = []

        def run(argv, *, env, **_kwargs):
            output = ""
            if argv == [config["backup_hook"]]:
                self.assertEqual(env["BARVEL_RELEASE_APP_IMAGE"], APP_IMAGE)
                self.assertEqual(env["BARVEL_RELEASE_WEB_IMAGE"], WEB_IMAGE)
                return subprocess.CompletedProcess(argv, self.service.run(env), "", "")
            if threading.current_thread().name.startswith("reload"):
                reload_images.append((env["BARVEL_RELEASE_APP_IMAGE"], env["BARVEL_RELEASE_WEB_IMAGE"]))
            if "migrate" in argv:
                migrating.set()
                self.assertTrue(resume.wait(5))
            elif argv[1:3] == ["image", "inspect"]:
                output = commit
            elif "ps" in argv:
                output = "container"
            elif argv[1] == "inspect":
                output = "healthy"
            return subprocess.CompletedProcess(argv, 0, output, "")

        flock = fcntl.flock

        def observe_flock(fd, flags):
            if threading.current_thread().name.startswith("reload"):
                reload_lock_attempt.set()
            return flock(fd, flags)

        deployment = controller.DeploymentController(config, runner=run)
        with ThreadPoolExecutor(thread_name_prefix="deploy") as deploy_pool, ThreadPoolExecutor(thread_name_prefix="reload") as reload_pool, patch.object(fcntl, "flock", side_effect=observe_flock):
            deployed = deploy_pool.submit(deployment.handle, {"action": "deploy", "commit": commit, "app_image": app, "web_image": web})
            try:
                self.assertTrue(migrating.wait(5))
                prior_backup_count = len(self.runner.commands)
                self.assertGreater(prior_backup_count, 0)
                with contextlib.redirect_stderr(io.StringIO()) as stderr:
                    self.assertEqual(self.service.run({}), 1)
                self.assertIn("lock", stderr.getvalue().lower())
                self.assertEqual(len(self.runner.commands), prior_backup_count)
                reloaded = reload_pool.submit(deployment.reload_configuration)
                self.assertTrue(reload_lock_attempt.wait(5))
                self.assertFalse(reloaded.done())
                self.assertEqual(reload_images, [])
            finally:
                resume.set()
            self.assertEqual(deployed.result(timeout=5)["current"]["commit"], commit)
            self.assertEqual(reloaded.result(timeout=5)["current"]["commit"], commit)
        self.assertTrue(reload_images)
        self.assertEqual(set(reload_images), {(app, web)})
        self.assertEqual(self.service.run({}), 0)
        self.assertIn(app, self.runner.commands[-4])

    def test_scheduled_backup_refuses_an_unfinished_release_transition(self) -> None:
        self.manifest_file.with_name("release-transition.json").write_text("{}")
        self.assertEqual(self.service.run({}), 1)
        self.assertEqual(self.runner.commands, [])
        self.assertEqual(list(self.stage_root.iterdir()), [])

    def test_timer_declares_four_utc_runs_six_hours_apart(self) -> None:
        timer = (ROOT / "deploy/systemd/barvel-backup.timer").read_text()
        self.assertIn("OnCalendar=*-*-* 00,06,12,18:00:00 UTC", timer)
        self.assertIn("Persistent=true", timer)


if __name__ == "__main__":
    unittest.main()
