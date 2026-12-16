#!/usr/bin/env python3
"""Create encrypted off-site PostgreSQL and application-storage backups."""
from __future__ import annotations

import argparse
import fcntl
import json
import os
import re
import shutil
import stat
import subprocess
import sys
import tarfile
import tempfile
from pathlib import Path
from typing import BinaryIO, Callable

DEFAULT_CONFIG = Path("/opt/apps/barvel/config/backup.json")
DEFAULT_MANIFEST = Path("/opt/apps/barvel/state/current.json")
IMAGE_PATTERN = re.compile(r"^ghcr\.io/[a-zA-Z0-9._-]+/barvel-(?:app|web)@sha256:[a-f0-9]{64}$")
ALLOWED_ENV_PREFIXES = ("RESTIC_", "AWS_", "B2_", "AZURE_", "GOOGLE_")


class BackupError(Exception):
    """A configuration or external backup operation failed safely."""


def command_runner(
    argv: list[str], *, stdout: BinaryIO | None = None, env: dict[str, str] | None = None, timeout: int
) -> subprocess.CompletedProcess[bytes]:
    return subprocess.run(argv, stdout=stdout, stderr=subprocess.PIPE, env=env, timeout=timeout, check=False)


class BackupService:
    def __init__(
        self,
        config_path: Path,
        *,
        runner: Callable[..., subprocess.CompletedProcess[bytes]] = command_runner,
        manifest_path: Path = DEFAULT_MANIFEST,
        trusted_root: Path = Path("/"),
        expected_uid: int = 0,
    ) -> None:
        self.config_path = config_path
        self.runner = runner
        self.manifest_path = manifest_path
        self.trusted_root = trusted_root.absolute()
        self.expected_uid = expected_uid

    def run(self, environ: dict[str, str], *, lock_timeout: int = 0) -> int:
        stage: Path | None = None
        try:
            config = self._load_config()
            if not config["provider_configured"]:
                raise BackupError("Encrypted off-site backup provider is not configured; backup remains pending.")
            restic_env = self._load_restic_environment(config)
            if not restic_env:
                raise BackupError("Root-owned restic environment is unavailable; no backup was created.")

            lock_held = environ.get("BARVEL_OPERATION_LOCK_HELD") == "1"
            if lock_held:
                if environ.get("BACKUP_REASON") != "predeploy":
                    raise BackupError("Predeploy lock bypass requires BACKUP_REASON=predeploy.")
                if not self._valid_image(environ.get("BARVEL_RELEASE_APP_IMAGE"), "app") or not self._valid_image(environ.get("BARVEL_RELEASE_WEB_IMAGE"), "web"):
                    raise BackupError("Predeploy backup requires trusted immutable app and web image digests.")

            with self._operation_lock(Path(config["operation_lock"]), lock_held, lock_timeout):
                transition = self.manifest_path.with_name("release-transition.json")
                if not lock_held and transition.exists():
                    raise BackupError("Release transition incomplete; resolve it before scheduled backup.")
                manifest = self._release_manifest(environ) if lock_held else self._manifest_from_disk()
                staging_root = self._staging_root(Path(config["staging_dir"]))
                stage = Path(tempfile.mkdtemp(prefix="backup-", dir=staging_root))
                os.chmod(stage, 0o700)
                dump_path = stage / "postgres.dump"
                files_path = stage / "app-storage.tar"
                compose_env = {
                    "PATH": "/usr/bin:/bin",
                    "LANG": "C.UTF-8",
                    "BARVEL_RELEASE_APP_IMAGE": manifest["app_image"],
                    "BARVEL_RELEASE_WEB_IMAGE": manifest["web_image"],
                }
                self._run_to_file([
                    "/usr/bin/docker", "compose", "--project-name", "barvel", "--file", config["compose_file"],
                    "--env-file", config["compose_env"], "exec", "-T", "postgres", "pg_dump", "-Fc",
                    "-U", config["database_user"], "-d", config["database_name"],
                ], dump_path, compose_env, "PostgreSQL dump failed")
                self._run_to_file([
                    "/usr/bin/docker", "run", "--rm", "--network", "none", "--read-only", "--cap-drop", "ALL",
                    "--user", "10001:10001", "--entrypoint", "tar", "--mount",
                    "type=volume,src=" + config["app_volume"] + ",dst=/data,readonly", manifest["app_image"],
                    "-C", "/data", "-cf", "-", ".",
                ], files_path, compose_env, "Application storage archive failed")
                protected_files = self._protected_files()
                if protected_files:
                    archive_path = stage / "host-config-and-secrets.tar"
                    with tarfile.open(archive_path, "w") as archive:
                        for source in protected_files:
                            archive.add(source, arcname=source.relative_to(self.trusted_root / "opt/apps/barvel"), recursive=False)
                    os.chmod(archive_path, 0o600)
                backup_paths = [str(dump_path), str(files_path)]
                if protected_files:
                    backup_paths.append(str(archive_path))
                self._run_restic(["backup", "--tag", "barvel", "--tag", environ.get("BACKUP_REASON", "periodic"), *backup_paths], restic_env)
                self._run_restic(["check"], restic_env)
                self._run_restic([
                    "forget", "--tag", "barvel", "--group-by", "host,tags", "--keep-within", "24h",
                    "--keep-daily", "7", "--keep-weekly", "4", "--keep-monthly", "3",
                ], restic_env)
            shutil.rmtree(stage)
            return 0
        except (BackupError, OSError, ValueError, json.JSONDecodeError, subprocess.TimeoutExpired) as error:
            print(f"backup: {error}", file=sys.stderr)
            if stage is not None and stage.exists():
                print(f"backup: private plaintext staging retained at {stage}; follow documented cleanup procedure.", file=sys.stderr)
            return 1

    def _load_config(self) -> dict[str, object]:
        self._validate_owned_path(self.config_path, "file")
        try:
            config = json.loads(self.config_path.read_text())
        except (OSError, json.JSONDecodeError) as error:
            raise BackupError("Root backup configuration is unreadable or malformed.") from error
        required = {
            "provider_configured", "restic_env_file", "staging_dir", "operation_lock", "compose_file", "compose_env",
            "database_user", "database_name", "app_volume",
        }
        if not isinstance(config, dict) or set(config) != required or type(config["provider_configured"]) is not bool:
            raise BackupError("Backup configuration has an invalid schema.")
        for key in required - {"provider_configured"}:
            if not isinstance(config[key], str) or not config[key]:
                raise BackupError("Backup configuration contains an invalid path or fixed setting.")
        if config["app_volume"] != "barvel_app_storage":
            raise BackupError("Configured application volume does not match the fixed production volume.")
        self._validate_owned_path(Path(str(config["compose_file"])), "file")
        self._validate_owned_path(Path(str(config["compose_env"])), "file")
        self._validate_owned_path(Path(str(config["staging_dir"])), "private_directory")
        self._validate_owned_path(Path(str(config["operation_lock"])).parent, "directory")
        return config

    def _load_restic_environment(self, config: dict[str, object]) -> dict[str, str]:
        path = Path(str(config["restic_env_file"]))
        try:
            self._validate_owned_path(path, "private_file")
        except BackupError:
            if not config["provider_configured"]:
                return {}
            raise BackupError("Root-owned restic environment file is missing or unsafe.")
        values: dict[str, str] = {}
        for line in path.read_text().splitlines():
            line = line.strip()
            if not line or line.startswith("#"):
                continue
            key, separator, value = line.partition("=")
            if not separator or not key.isidentifier() or not key.startswith(ALLOWED_ENV_PREFIXES) or not value:
                raise BackupError("Restic environment file contains an unsupported setting.")
            values[key] = value
        if config["provider_configured"]:
            repository = values.get("RESTIC_REPOSITORY")
            password_file = values.get("RESTIC_PASSWORD_FILE")
            if not repository or not password_file:
                raise BackupError("Restic repository and password-file settings are required.")
            self._validate_owned_path(Path(password_file), "private_file")
        return values

    def _release_manifest(self, environ: dict[str, str]) -> dict[str, str]:
        if environ.get("BARVEL_OPERATION_LOCK_HELD") == "1":
            app_image = environ.get("BARVEL_RELEASE_APP_IMAGE", "")
            web_image = environ.get("BARVEL_RELEASE_WEB_IMAGE", "")
            if self._valid_image(app_image, "app") and self._valid_image(web_image, "web"):
                return {"app_image": app_image, "web_image": web_image}
        return self._manifest_from_disk()

    def _manifest_from_disk(self) -> dict[str, str]:
        self._validate_owned_path(self.manifest_path, "file")
        try:
            data = json.loads(self.manifest_path.read_text())
        except (OSError, json.JSONDecodeError) as error:
            raise BackupError("Root release manifest is unavailable or malformed.") from error
        if not isinstance(data, dict) or not isinstance(data.get("commit"), str) or not re.fullmatch(r"[a-f0-9]{40}", data["commit"]):
            raise BackupError("Root release manifest has an invalid commit.")
        app_image = data.get("app_image")
        web_image = data.get("web_image")
        if not self._valid_image(app_image, "app") or not self._valid_image(web_image, "web"):
            raise BackupError("Root release manifest must contain immutable app and web image digests.")
        return {"app_image": app_image, "web_image": web_image}

    @staticmethod
    def _valid_image(image: object, role: str) -> bool:
        return isinstance(image, str) and IMAGE_PATTERN.fullmatch(image) is not None and f"barvel-{role}@" in image

    def _protected_files(self) -> list[Path]:
        root = self.trusted_root / "opt/apps/barvel"
        candidates = (
            root / "config/compose.production.yml",
            root / "config/compose.env",
            root / "config/backup.json",
            root / "state/current.json",
            root / "state/releases.json",
            root / "secrets/app.env",
            root / "secrets/postgres-password",
        )
        files: list[Path] = []
        for path in candidates:
            if self._validate_owned_path(path, "file", allow_missing=True):
                files.append(path)
        return files

    def _staging_root(self, path: Path) -> Path:
        self._validate_owned_path(path, "private_directory")
        return path

    def _validate_owned_path(self, path: Path, kind: str, *, allow_missing: bool = False) -> bool:
        if not path.is_absolute():
            raise BackupError("Security-sensitive paths must be absolute.")
        try:
            relative = path.relative_to(self.trusted_root)
        except ValueError as error:
            raise BackupError("Security-sensitive paths must remain beneath the trusted root.") from error
        if ".." in relative.parts:
            raise BackupError("Security-sensitive paths cannot traverse above their trusted root.")

        current = self.trusted_root
        root_info = current.lstat()
        if not stat.S_ISDIR(root_info.st_mode) or root_info.st_uid != self.expected_uid or root_info.st_mode & 0o022:
            raise BackupError("Trusted root must be an owned directory not writable by group or world.")
        components = relative.parts
        if not components:
            components = (".",)
        for index, component in enumerate(components):
            if component == ".":
                candidate = current
            else:
                candidate = current / component
            try:
                info = candidate.lstat()
            except FileNotFoundError:
                if allow_missing:
                    return False
                raise BackupError("A required root-owned security path is missing.")
            if candidate.is_symlink() or info.st_uid != self.expected_uid:
                raise BackupError("Security-sensitive paths must be owned by the trusted UID and contain no symlinks.")
            is_final = index == len(components) - 1
            if not is_final:
                if not stat.S_ISDIR(info.st_mode) or info.st_mode & 0o022:
                    raise BackupError("Security-sensitive parent directories must be trusted and not group/world-writable.")
            elif kind in {"directory", "private_directory"}:
                if not stat.S_ISDIR(info.st_mode) or info.st_mode & (0o077 if kind == "private_directory" else 0o022):
                    raise BackupError("Security-sensitive directories have unsafe type, owner, or permissions.")
            elif kind in {"file", "private_file"}:
                if not stat.S_ISREG(info.st_mode) or info.st_mode & (0o077 if kind == "private_file" else 0o022):
                    raise BackupError("Security-sensitive files must be regular and have safe permissions.")
            else:
                raise BackupError("Unknown security path type.")
            current = candidate
        return True

    def _operation_lock(self, path: Path, already_held: bool, timeout: int):
        class Lock:
            def __enter__(self_nonlocal):
                if already_held:
                    return None
                self._validate_owned_path(path, "file", allow_missing=True)
                descriptor = os.open(path, os.O_CREAT | os.O_RDWR | getattr(os, "O_NOFOLLOW", 0), 0o600)
                info = os.fstat(descriptor)
                if not stat.S_ISREG(info.st_mode) or info.st_uid != self.expected_uid or info.st_mode & 0o022:
                    os.close(descriptor)
                    raise BackupError("Shared operation lock file has unsafe ownership or permissions.")
                self_nonlocal.handle = os.fdopen(descriptor, "w")
                try:
                    flags = fcntl.LOCK_EX | (fcntl.LOCK_NB if timeout == 0 else 0)
                    fcntl.flock(self_nonlocal.handle.fileno(), flags)
                except BlockingIOError as error:
                    self_nonlocal.handle.close()
                    raise BackupError("Another deployment or backup operation holds the shared operation lock.") from error
                return self_nonlocal.handle

            def __exit__(self_nonlocal, *_: object) -> None:
                if not already_held:
                    fcntl.flock(self_nonlocal.handle.fileno(), fcntl.LOCK_UN)
                    self_nonlocal.handle.close()

        return Lock()

    def _run_to_file(self, argv: list[str], destination: Path, env: dict[str, str], failure: str) -> None:
        descriptor = os.open(destination, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(descriptor, "wb") as output:
            result = self.runner(argv, stdout=output, env=env, timeout=3600)
        if result.returncode != 0 or destination.stat().st_size == 0:
            raise BackupError(f"{failure} (exit {result.returncode}).")

    def _run_restic(self, arguments: list[str], restic_env: dict[str, str]) -> None:
        env = {"PATH": "/usr/bin:/bin", "LANG": "C.UTF-8", "XDG_CACHE_HOME": str(self.config_path.parent.parent / "backups/cache"), **restic_env}
        result = self.runner(["/usr/bin/restic", *arguments], env=env, timeout=3600)
        if result.returncode != 0:
            raise BackupError(f"restic {arguments[0]} failed (exit {result.returncode}); encrypted backup status is not confirmed.")


def main() -> int:
    if os.geteuid() != 0:
        print("backup: must run as root.", file=sys.stderr)
        return 1
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config", type=Path, default=DEFAULT_CONFIG)
    args = parser.parse_args()
    return BackupService(args.config, trusted_root=Path("/"), expected_uid=0).run(dict(os.environ))


if __name__ == "__main__":
    raise SystemExit(main())
