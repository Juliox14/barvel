from __future__ import annotations

import json
import os
import subprocess
import tempfile
import unittest
from pathlib import Path
from typing import Any


ROOT = Path(__file__).resolve().parents[2]
ENTRYPOINT = ROOT / "deploy/runtime/entrypoint.sh"
COMPOSE = ROOT / "deploy/compose.production.yml"


class RuntimeEntrypointTests(unittest.TestCase):
    def run_entrypoint(self, *arguments: str, **environment: str) -> subprocess.CompletedProcess[str]:
        process_environment = os.environ.copy()
        process_environment.update(environment)
        return subprocess.run(
            ["sh", str(ENTRYPOINT), *arguments],
            cwd=ROOT,
            env=process_environment,
            text=True,
            capture_output=True,
            check=False,
        )

    def test_rejects_unapproved_command(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            env_file = Path(directory) / "app.env"
            env_file.write_text("APP_KEY=base64:nonsecret-test-key\n", encoding="utf-8")
            result = self.run_entrypoint(
                "sh",
                "-c",
                "echo should-not-run",
                APP_ENV_FILE=str(env_file),
            )

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("unsupported runtime command", result.stderr.lower())
        self.assertNotIn("should-not-run", result.stdout)

    def test_rejects_missing_runtime_environment_file(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            missing_env_file = str(Path(directory) / "missing.env")
            result = self.run_entrypoint("php-fpm", APP_ENV_FILE=missing_env_file)

        self.assertNotEqual(result.returncode, 0)
        self.assertIn("runtime environment file", result.stderr.lower())


class ProductionComposeTests(unittest.TestCase):
    def test_legacy_image_keys_do_not_supply_production_images(self) -> None:
        template = (ROOT / "deploy/templates/compose.env.example").read_text(encoding="utf-8")
        for role in ("APP", "WEB"):
            self.assertNotIn(f"BARVEL_{role}_IMAGE=", template)
            self.assertNotIn(f"BARVEL_RELEASE_{role}_IMAGE=", template)
        self.compose_config("quiet", legacy=True)

    def compose_config(self, output_format: str = "json", *, legacy: bool = False) -> dict[str, Any]:
        with tempfile.TemporaryDirectory() as directory:
            app_env_file = Path(directory) / "app.env"
            password_file = Path(directory) / "postgres-password"
            app_env_file.write_text("APP_KEY=base64:test-only-value\n", encoding="utf-8")
            password_file.write_text("test-only-password\n", encoding="utf-8")
            env_file = Path(directory) / "compose.env"
            prefix = "BARVEL" if legacy else "BARVEL_RELEASE"
            env_file.write_text(
                "\n".join(
                    [
                        f"{prefix}_APP_IMAGE=ghcr.io/example/barvel-app@sha256:" + "a" * 64,
                        f"{prefix}_WEB_IMAGE=ghcr.io/example/barvel-web@sha256:" + "b" * 64,
                        f"BARVEL_ENV_FILE={app_env_file}",
                        f"PG_PASSWORD_FILE={password_file}",
                        "APP_HOST=barvel.example.test",
                        "CADDY_TRUSTED_IP=172.30.0.2",
                        "PG_DATABASE=barvel_test",
                        "PG_USERNAME=barvel_test",
                    ]
                )
                + "\n",
                encoding="utf-8",
            )
            command = ["docker", "compose"]
            if output_format == "json":
                command.extend(["--profile", "ops"])
            command.extend([
                "--env-file",
                str(env_file),
                "-f",
                str(COMPOSE),
                "config",
            ])
            if output_format == "json":
                command.extend(["--format", "json"])
            elif output_format == "quiet":
                command.append("--quiet")
            else:
                raise ValueError(f"unsupported Compose config output format: {output_format}")
            result = subprocess.run(
                command,
                cwd=ROOT,
                text=True,
                capture_output=True,
                check=False,
            )

        if legacy:
            self.assertNotEqual(result.returncode, 0)
            self.assertEqual(result.stdout, "")
            self.assertIn("BARVEL_RELEASE_", result.stderr)
            return {}
        self.assertEqual(result.returncode, 0, msg=result.stderr)
        return json.loads(result.stdout) if output_format == "json" else {}

    def test_compose_quiet_configuration_accepts_synthetic_nonsecret_environment(self) -> None:
        self.compose_config("quiet")

    def test_uses_named_services_and_digest_pinned_shared_app_image(self) -> None:
        config = self.compose_config()
        services = config["services"]
        self.assertEqual(
            set(services),
            {"web", "app", "worker", "scheduler", "postgres", "artisan"},
        )
        app_image = services["app"]["image"]
        self.assertRegex(app_image, r"@sha256:[a-f0-9]{64}$")
        self.assertEqual(services["worker"]["image"], app_image)
        self.assertEqual(services["scheduler"]["image"], app_image)
        self.assertEqual(services["artisan"]["image"], app_image)
        self.assertNotEqual(services["web"]["image"], app_image)
        self.assertRegex(services["web"]["image"], r"@sha256:[a-f0-9]{64}$")

    def test_exposes_only_nginx_on_proxy_network_and_keeps_app_private(self) -> None:
        config = self.compose_config()
        services = config["services"]
        for name, service in services.items():
            self.assertNotIn("ports", service, f"{name} must not publish a host port")
        web = services["web"]
        self.assertEqual(web["networks"]["proxy"]["aliases"], ["barvel-web"])
        self.assertIn("private", web["networks"])
        self.assertIn("private", services["app"]["networks"])
        self.assertNotIn("proxy", services["app"]["networks"])
        self.assertNotIn("private", services["postgres"]["networks"])
        self.assertIn("database", services["postgres"]["networks"])

    def test_nginx_rejects_unknown_hosts_and_resolves_replaced_app_containers(self) -> None:
        nginx_config = (ROOT / "deploy/runtime/nginx/default.conf.template").read_text(encoding="utf-8")
        self.assertIn("listen 80 default_server", nginx_config)
        self.assertIn("return 444", nginx_config)
        self.assertIn("allow 127.0.0.1", nginx_config)
        self.assertIn("allow ${CADDY_TRUSTED_IP}", nginx_config)
        self.assertIn("deny all", nginx_config)
        self.assertIn("resolver 127.0.0.11 valid=10s", nginx_config)
        self.assertIn("set $app_upstream app:9000", nginx_config)
        self.assertIn("fastcgi_param HTTP_X_FORWARDED_HOST $host", nginx_config)
        self.assertIn("fastcgi_param HTTP_X_FORWARDED_PORT 443", nginx_config)
        self.assertIn("fastcgi_param HTTP_X_FORWARDED_PROTO https", nginx_config)

    def test_maintenance_volume_preserves_laravels_down_file_across_php_services(self) -> None:
        config = self.compose_config()
        services = config["services"]
        for service_name in ("app", "worker", "scheduler", "artisan"):
            mounts = services[service_name]["volumes"]
            self.assertTrue(
                any(
                    mount["source"] == "maintenance_state"
                    and mount["target"] == "/var/www/html/storage/framework"
                    for mount in mounts
                ),
                f"{service_name} must share Laravel's framework directory for down/up state",
            )
            self.assertNotIn(
                "/var/www/html/storage/framework/down",
                services[service_name].get("tmpfs", []),
            )
        entrypoint = ENTRYPOINT.read_text(encoding="utf-8")
        self.assertNotIn('"$APP_ROOT/storage/framework/down"', entrypoint)
        app_tmpfs = services["app"]["tmpfs"]
        for cache_path in (
            "/var/www/html/storage/framework/cache",
            "/var/www/html/storage/framework/sessions",
            "/var/www/html/storage/framework/views",
        ):
            self.assertTrue(any(cache_path in mount for mount in app_tmpfs))

    def test_nginx_runtime_is_non_root_and_has_only_port_binding_capability(self) -> None:
        dockerfile = (ROOT / "Dockerfile").read_text(encoding="utf-8")
        nginx_stage = dockerfile.split("FROM nginx:1.27-alpine AS web", maxsplit=1)[1]
        self.assertIn("USER 101:101", nginx_stage)
        web = self.compose_config()["services"]["web"]
        self.assertEqual(web["cap_drop"], ["ALL"])
        self.assertEqual(web["cap_add"], ["NET_BIND_SERVICE"])
        self.assertIn("no-new-privileges:true", web["security_opt"])
        self.assertTrue(any("/etc/nginx/conf.d:uid=101,gid=101" in mount for mount in web["tmpfs"]))

    def test_production_healthcheck_uses_expected_host_and_runtime_secrets_are_files(self) -> None:
        config = self.compose_config()
        services = config["services"]
        web_healthcheck = services["web"]["healthcheck"]
        self.assertIn("barvel.example.test", " ".join(web_healthcheck["test"]))
        self.assertEqual(services["web"]["environment"]["CADDY_TRUSTED_IP"], "172.30.0.2")
        app_mounts = services["app"]["volumes"]
        self.assertTrue(
            any(mount["target"] == "/var/www/html/.env" and mount["read_only"] for mount in app_mounts)
        )
        postgres = services["postgres"]
        self.assertTrue(postgres["secrets"])
        self.assertNotIn("POSTGRES_PASSWORD", postgres.get("environment", {}))


if __name__ == "__main__":
    unittest.main()
