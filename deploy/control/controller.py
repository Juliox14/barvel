from __future__ import annotations

import fcntl
import json
import os
import re
import socket
import sys
import stat
import subprocess
import time
from contextlib import contextmanager
from pathlib import Path
from typing import Any, Callable

CONFIG_PATH = Path("/opt/apps/barvel/config/deploy.json")
SOCKET_PATH = "/run/barvel-deploy.sock"
DOCKER_CONFIG_DIR = Path("/opt/apps/barvel/secrets/docker")
OPERATION_LOCK_NAME = "operation.lock"
MAX_REQUEST_BYTES = 4096
REQUEST_TIMEOUT = 10
COMMAND_TIMEOUT = 120
COMMIT_RE = re.compile(r"[0-9a-f]{40}\Z")
DIGEST_RE = re.compile(r"sha256:[0-9a-f]{64}\Z")
CONFIG_KEYS = {
    "app_repository", "web_repository", "compose_file", "compose_env", "state_dir",
    "backup_hook", "app_host", "deploy_uid", "health_attempts", "health_interval",
}


def _safe_config_file(path: Path) -> None:
    info = path.stat()
    if info.st_uid != 0 or info.st_mode & (stat.S_IWGRP | stat.S_IWOTH):
        raise ValueError(f"privileged configuration is not root-owned and protected: {path}")
    for parent in path.parents:
        if parent == Path("/"):
            continue
        parent_info = parent.stat()
        if parent_info.st_uid != 0 or parent_info.st_mode & (stat.S_IWGRP | stat.S_IWOTH):
            raise ValueError(f"privileged path parent is not root-owned and protected: {parent}")


def load_config() -> dict[str, Any]:
    _safe_config_file(CONFIG_PATH)
    config = json.loads(CONFIG_PATH.read_text(encoding="utf-8"))
    validate_config(config)
    for name in ("compose_file", "compose_env", "backup_hook"):
        _safe_config_file(Path(config[name]))
    docker_config = DOCKER_CONFIG_DIR / "config.json"
    directory_info = DOCKER_CONFIG_DIR.stat()
    config_info = docker_config.stat()
    if directory_info.st_uid != 0 or directory_info.st_mode & 0o077:
        raise ValueError("Docker credential directory must be root-only")
    if config_info.st_uid != 0 or config_info.st_mode & 0o077:
        raise ValueError("Docker config.json must be root-owned and root-only")
    _safe_config_file(docker_config)
    return config


def validate_config(config: dict[str, Any], *, allow_test_paths: bool = False) -> None:
    if type(config) is not dict or set(config) != CONFIG_KEYS:
        raise ValueError("deploy.json must contain exactly the documented configuration keys")
    for name in ("app_repository", "web_repository"):
        value = config[name]
        if not isinstance(value, str) or not re.fullmatch(r"[a-z0-9.-]+(?:/[a-z0-9._-]+)+", value):
            raise ValueError(f"invalid fixed repository in deploy.json: {name}")
    for name in ("compose_file", "compose_env", "state_dir", "backup_hook"):
        value = config[name]
        if not isinstance(value, str) or (not allow_test_paths and not value.startswith("/opt/apps/barvel/")) or ".." in Path(value).parts:
            raise ValueError(f"invalid fixed path in deploy.json: {name}")
    if not isinstance(config["app_host"], str) or not re.fullmatch(r"[A-Za-z0-9.-]+", config["app_host"]):
        raise ValueError("invalid app_host in deploy.json")
    if type(config["deploy_uid"]) is not int or config["deploy_uid"] < 1:
        raise ValueError("invalid deploy_uid in deploy.json")
    if type(config["health_attempts"]) is not int or not 1 <= config["health_attempts"] <= 30:
        raise ValueError("health_attempts must be between 1 and 30")
    if type(config["health_interval"]) not in (int, float) or not 0 <= config["health_interval"] <= 30:
        raise ValueError("health_interval must be between 0 and 30")


def parse_request(payload: bytes) -> dict[str, str]:
    if not payload.endswith(b"\n") or len(payload) > MAX_REQUEST_BYTES:
        raise ValueError("request must be one bounded JSON line")
    value = json.loads(payload[:-1].decode("utf-8"))
    if type(value) is not dict or not isinstance(value.get("action"), str):
        raise ValueError("request must be a JSON object with an action")
    action = value["action"]
    keys = {"status": {"action"}, "deploy": {"action", "commit", "app_image", "web_image"}, "rollback": {"action", "commit"}}
    if action not in keys or set(value) != keys[action]:
        raise ValueError("unsupported action or unexpected request keys")
    if action == "deploy":
        if not isinstance(value["commit"], str) or not COMMIT_RE.fullmatch(value["commit"]):
            raise ValueError("commit must be 40 lowercase hexadecimal characters")
        for name in ("app_image", "web_image"):
            if not isinstance(value[name], str):
                raise ValueError("image reference must be a string")
    if action == "rollback" and (not isinstance(value["commit"], str) or not COMMIT_RE.fullmatch(value["commit"])):
        raise ValueError("commit must be 40 lowercase hexadecimal characters")
    return value


def serve_once(socket_path: str, deployment: "DeploymentController", peer_config: dict[str, int]) -> None:
    server = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    try:
        server.bind(socket_path)
        os.chmod(socket_path, 0o660)
        server.listen(1)
        connection, _ = server.accept()
        connection.settimeout(REQUEST_TIMEOUT)
        if hasattr(socket, "SO_PEERCRED"):
            _, uid, _ = __import__("struct").unpack("3i", connection.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
            if uid not in (0, peer_config["deploy_uid"]):
                raise ValueError("peer uid is not authorized")
        payload = bytearray()
        while len(payload) <= MAX_REQUEST_BYTES:
            chunk = connection.recv(min(1024, MAX_REQUEST_BYTES + 1 - len(payload)))
            if not chunk:
                break
            payload.extend(chunk)
            if b"\n" in chunk:
                break
        if payload.count(b"\n") != 1 or not payload.endswith(b"\n"):
            raise ValueError("request must contain exactly one JSON line")
        request = parse_request(bytes(payload))
        result = deployment.handle(request)
        response = {"ok": True, "result": result}
    except Exception as error:
        response = {"ok": False, "error": str(error), "recovery": "If maintenance is active, keep it active and inspect logs; use explicit rollback only after operator compatibility review."}
    try:
        if 'connection' in locals():
            connection.sendall(json.dumps(response, separators=(",", ":")).encode() + b"\n")
            connection.close()
    finally:
        server.close()
        try:
            os.unlink(socket_path)
        except FileNotFoundError:
            pass


class DeploymentController:
    def __init__(self, config: dict[str, Any], runner: Callable[..., subprocess.CompletedProcess[str]] = subprocess.run):
        self.runner = runner
        self.testing = runner is not subprocess.run
        validate_config(config, allow_test_paths=self.testing)
        self.config = dict(config)
        self.state_dir = Path(config["state_dir"])
        self.current_path = self.state_dir / "current.json"
        self.releases_path = self.state_dir / "releases.json"
        self.lock_path = self.state_dir / OPERATION_LOCK_NAME
        self.transition_path = self.state_dir / "release-transition.json"

    def handle(self, request: dict[str, str]) -> dict[str, Any]:
        action = request["action"]
        self._validate_state_directory()
        if action == "status":
            return {"current": self._current()}
        with self._operation_lock():
            if action == "deploy":
                return self._deploy(request)
            return self._rollback(request["commit"])

    @contextmanager
    def _operation_lock(self):
        self._validate_state_directory()
        self.state_dir.mkdir(mode=0o750, parents=True, exist_ok=True)
        self._validate_state_directory()
        with self.lock_path.open("a", encoding="utf-8") as lock:
            fcntl.flock(lock.fileno(), fcntl.LOCK_EX)
            yield

    def reload_configuration(self) -> dict[str, Any]:
        with self._operation_lock():
            if self.transition_path.exists():
                raise RuntimeError("release transition incomplete; inspect state before explicit release recovery")
            current = self._current()
            if current is None:
                raise ValueError("no active release; deploy a release before reloading configuration")
            app, web = current["app_image"], current["web_image"]
            self._compose("config", "--quiet", app=app, web=web)
            self._verify_images(current)
            try:
                self._quiesce(current)
                self._replace_runtime(current)
            except Exception as error:
                maintenance = self._request_maintenance(current)
                raise RuntimeError(
                    f"configuration reload failed ({error}); {maintenance}; "
                    "restore or correct the protected configuration under the operation lock, "
                    "then release the lock and rerun reload"
                ) from error
            return {"message": "configuration reloaded without changing the release", "current": current}

    def _quiesce(self, manifest: dict[str, str]) -> None:
        app, web = manifest["app_image"], manifest["web_image"]
        self._compose("stop", "scheduler", "worker", app=app, web=web)
        self._compose("run", "--rm", "--no-deps", "artisan", "artisan", "down", app=app, web=web)

    def _replace_runtime(self, manifest: dict[str, str]) -> None:
        app, web = manifest["app_image"], manifest["web_image"]
        self._compose("up", "-d", "--no-deps", "--force-recreate", "app", "web", "worker", "scheduler", app=app, web=web)
        self._wait_healthy("app", app, web)
        self._wait_healthy("web", app, web)
        self._compose("run", "--rm", "--no-deps", "artisan", "artisan", "up", app=app, web=web)
        self._smoke_test(manifest)

    def _request_maintenance(self, manifest: dict[str, str]) -> str:
        app, web = manifest["app_image"], manifest["web_image"]
        try:
            self._compose("run", "--rm", "--no-deps", "artisan", "artisan", "down", app=app, web=web)
        except Exception:
            return "maintenance re-entry could not be confirmed"
        return "maintenance remains active"

    def _validate_state_directory(self) -> None:
        if self.testing:
            return
        path = self.state_dir if self.state_dir.exists() else self.state_dir.parent
        while path != Path("/"):
            info = path.stat()
            if info.st_uid != 0 or info.st_mode & (stat.S_IWGRP | stat.S_IWOTH):
                raise ValueError(f"release state path is not root-owned and protected: {path}")
            path = path.parent

    def _current(self) -> dict[str, Any] | None:
        try:
            value = json.loads(self.current_path.read_text(encoding="utf-8"))
            self._validate_manifest(value)
            return value
        except FileNotFoundError:
            return None

    def _validate_manifest(self, item: Any) -> None:
        if type(item) is not dict or set(item) != {"commit", "app_image", "web_image"}:
            raise ValueError("release manifest is malformed")
        if not isinstance(item["commit"], str) or not COMMIT_RE.fullmatch(item["commit"]):
            raise ValueError("release commit is malformed")
        for field, repository in (("app_image", self.config["app_repository"]), ("web_image", self.config["web_repository"])):
            reference = item[field]
            if not isinstance(reference, str) or not reference.startswith(repository + "@") or not DIGEST_RE.fullmatch(reference[len(repository) + 1:]):
                raise ValueError(f"release {field} is not a configured immutable digest")

    def _reference(self, field: str, reference: str) -> str:
        repository = self.config["app_repository" if field == "app_image" else "web_repository"]
        if not isinstance(reference, str) or not reference.startswith(repository + "@") or not DIGEST_RE.fullmatch(reference[len(repository) + 1:]):
            raise ValueError(f"{field} must use the configured repository and a sha256 digest")
        return reference

    def _environment(self, app_image: str, web_image: str, extra: dict[str, str] | None = None) -> dict[str, str]:
        env = {"PATH": "/usr/sbin:/usr/bin:/sbin:/bin", "LANG": "C.UTF-8", "DOCKER_CONFIG": str(DOCKER_CONFIG_DIR), "BARVEL_RELEASE_APP_IMAGE": app_image, "BARVEL_RELEASE_WEB_IMAGE": web_image}
        if extra:
            env.update(extra)
        return env

    def _run(self, argv: list[str], *, env: dict[str, str] | None = None, timeout: int = COMMAND_TIMEOUT, check: bool = True) -> str:
        result = self.runner(argv, env=env or self._environment("", ""), timeout=timeout, text=True, capture_output=True, check=False)
        if result.returncode and check:
            raise RuntimeError(f"command failed ({result.returncode}): {' '.join(argv)}: {(result.stderr or result.stdout).strip()}")
        return result.stdout.strip()

    def _compose(self, *args: str, app: str, web: str, check: bool = True) -> str:
        command = ["/usr/bin/docker", "compose", "--project-name", "barvel", "--env-file", self.config["compose_env"], "-f", self.config["compose_file"], *args]
        return self._run(command, env=self._environment(app, web), check=check)

    def _labels(self, reference: str, app: str, web: str) -> str:
        return self._run(["/usr/bin/docker", "image", "inspect", "--format", '{{ index .Config.Labels "org.opencontainers.image.revision" }}', reference], env=self._environment(app, web))

    def _verify_images(self, manifest: dict[str, str]) -> None:
        for field in ("app_image", "web_image"):
            self._run(["/usr/bin/docker", "pull", manifest[field]], env=self._environment(manifest["app_image"], manifest["web_image"]))
            actual = self._labels(manifest[field], manifest["app_image"], manifest["web_image"])
            if actual != manifest["commit"]:
                raise RuntimeError(f"{field} OCI revision label does not match requested commit")

    def _wait_healthy(self, service: str, app: str, web: str) -> None:
        for attempt in range(self.config["health_attempts"]):
            container = self._compose("ps", "-q", service, app=app, web=web, check=False)
            if container:
                state = self._run(["/usr/bin/docker", "inspect", "--format", "{{.State.Health.Status}}", container], env=self._environment(app, web), check=False)
                if state == "healthy":
                    return
            if attempt + 1 < self.config["health_attempts"]:
                time.sleep(self.config["health_interval"])
        raise RuntimeError(f"service {service} did not become healthy within the configured checks")

    def _backup(self, manifest: dict[str, str]) -> None:
        self._run([self.config["backup_hook"]], env=self._environment(manifest["app_image"], manifest["web_image"], {
            "BACKUP_REASON": "predeploy", "BARVEL_OPERATION_LOCK_HELD": "1",
        }), timeout=900)

    def _deploy(self, request: dict[str, str]) -> dict[str, Any]:
        manifest = {"commit": request["commit"], "app_image": self._reference("app_image", request["app_image"]), "web_image": self._reference("web_image", request["web_image"])}
        current = self._current()
        if self.transition_path.exists():
            if current is not None:
                raise RuntimeError("release transition incomplete; inspect state and use explicit rollback after schema compatibility review")
            pending = json.loads(self.transition_path.read_text(encoding="utf-8"))
            if pending != manifest:
                raise ValueError("interrupted first deploy requires the same commit and image digests")
        if current and current["commit"] == manifest["commit"]:
            if current != manifest:
                raise ValueError("same commit cannot be deployed with different image digests")
            return {"message": "requested release is already active", "current": current}
        self._verify_images(manifest)
        app, web = manifest["app_image"], manifest["web_image"]
        self._compose("up", "-d", "--no-recreate", "postgres", app=app, web=web)
        self._wait_healthy("postgres", app, web)
        self._atomic_json(self.transition_path, manifest)
        try:
            if current is not None:
                self._quiesce(current)
            else:
                self._compose("run", "--rm", "--no-deps", "artisan", "artisan", "down", app=app, web=web)
            self._backup(current or manifest)
            self._compose("run", "--rm", "--no-deps", "artisan", "artisan", "migrate", "--force", app=app, web=web)
            self._replace_runtime(manifest)
            self._record(manifest)
        except Exception as error:
            maintenance = self._request_maintenance(manifest)
            raise RuntimeError(f"release failed ({error}); {maintenance}; transition retained; inspect deployment state before recovery") from error
        self._clear_transition()
        return {"message": "deployment completed", "current": manifest}

    def _smoke_test(self, manifest: dict[str, str]) -> None:
        for path in ("/up", "/login"):
            url = f"https://{self.config['app_host']}{path}"
            self._run(["/usr/bin/curl", "--fail", "--silent", "--show-error", "--max-time", "10", url], env=self._environment(manifest["app_image"], manifest["web_image"]))

    def _rollback(self, commit: str) -> dict[str, Any]:
        current = self._current()
        history = self._history()
        target = current if current and current["commit"] == commit else next(
            (item for item in history if item["commit"] == commit), None,
        )
        if target is None or current is None:
            raise ValueError("rollback target must be a known release in the successful manifest")
        self._validate_manifest(target)
        self._verify_images(target)
        self._atomic_json(self.transition_path, target)
        try:
            self._quiesce(current)
            self._backup(current)
            self._replace_runtime(target)
            self._record(target)
        except Exception as error:
            maintenance = self._request_maintenance(target)
            raise RuntimeError(f"rollback failed ({error}); {maintenance}; transition retained; inspect services before another explicit rollback") from error
        self._clear_transition()
        return {"message": "rollback/recovery completed; no migration or destructive cleanup was run", "current": target}

    def _history(self) -> list[dict[str, str]]:
        try:
            history = json.loads(self.releases_path.read_text(encoding="utf-8"))
        except FileNotFoundError:
            history = []
        if type(history) is not list:
            raise ValueError("release history is malformed")
        for item in history:
            self._validate_manifest(item)
        return history

    def _record(self, manifest: dict[str, str]) -> None:
        existing = self._history()
        distinct = [manifest] + [item for item in existing if item["commit"] != manifest["commit"]]
        distinct = distinct[:3]
        self.state_dir.mkdir(mode=0o750, parents=True, exist_ok=True)
        self._atomic_json(self.releases_path, distinct)
        self._atomic_json(self.current_path, manifest)

    def _clear_transition(self) -> None:
        self.transition_path.unlink()
        self._sync_directory(self.state_dir)

    @staticmethod
    def _atomic_json(path: Path, value: Any) -> None:
        temporary = path.with_name(path.name + ".tmp")
        with temporary.open("w", encoding="utf-8") as stream:
            os.fchmod(stream.fileno(), 0o640)
            json.dump(value, stream, separators=(",", ":"))
            stream.write("\n")
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
        DeploymentController._sync_directory(path.parent)

    @staticmethod
    def _sync_directory(path: Path) -> None:
        directory_fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(directory_fd)
        finally:
            os.close(directory_fd)


def main() -> int:
    if sys.argv[1:]:
        if sys.argv[1:] != ["reload"] or os.geteuid() != 0:
            print("local usage (root only): controller.py reload", file=sys.stderr)
            return 1
        try:
            print(json.dumps(DeploymentController(load_config()).reload_configuration()))
        except Exception as error:
            print(f"reload: {error}", file=sys.stderr)
            return 1
        return 0

    try:
        config = load_config()
        connection = socket.fromfd(0, socket.AF_UNIX, socket.SOCK_STREAM)
        uid = config["deploy_uid"]
        if hasattr(socket, "SO_PEERCRED"):
            _, peer_uid, _ = __import__("struct").unpack("3i", connection.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
            if peer_uid not in (0, uid):
                raise ValueError("peer uid is not authorized")
        connection.settimeout(REQUEST_TIMEOUT)
        payload = bytearray()
        while len(payload) <= MAX_REQUEST_BYTES:
            chunk = connection.recv(min(1024, MAX_REQUEST_BYTES + 1 - len(payload)))
            if not chunk:
                break
            payload.extend(chunk)
            if b"\n" in chunk:
                break
        request = parse_request(bytes(payload))
        response = {"ok": True, "result": DeploymentController(config).handle(request)}
    except Exception as error:
        response = {"ok": False, "error": str(error), "recovery": "If maintenance is active, keep it active and inspect logs; use explicit rollback only after operator compatibility review."}
    try:
        connection.sendall(json.dumps(response, separators=(",", ":")).encode() + b"\n")
    except (NameError, OSError):
        pass
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
