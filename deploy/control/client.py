from __future__ import annotations

import json
import re
import shlex
import socket
import sys
from typing import Any

SOCKET_PATH = "/run/barvel-deploy.sock"
COMMIT_RE = re.compile(r"[0-9a-f]{40}\Z")
IMAGE_RE = re.compile(r"[a-z0-9.-]+(?:/[a-z0-9._-]+)+@sha256:[0-9a-f]{64}\Z")


def parse_command(arguments: list[str]) -> dict[str, str]:
    if arguments == ["status"]:
        return {"action": "status"}
    if len(arguments) == 2 and arguments[0] == "rollback" and COMMIT_RE.fullmatch(arguments[1]):
        return {"action": "rollback", "commit": arguments[1]}
    if len(arguments) == 4 and arguments[0] == "deploy":
        _, commit, app_image, web_image = arguments
        if not COMMIT_RE.fullmatch(commit):
            raise ValueError("commit must be 40 lowercase hexadecimal characters")
        if not IMAGE_RE.fullmatch(app_image) or not IMAGE_RE.fullmatch(web_image):
            raise ValueError("images must be repository@sha256:<64 lowercase hexadecimal characters>")
        return {"action": "deploy", "commit": commit, "app_image": app_image, "web_image": web_image}
    raise ValueError("usage: request deploy <40-hex-commit> <app-repo@sha256:digest> <web-repo@sha256:digest> | rollback <known-commit> | status")


def execute(arguments: list[str], *, socket_path: str = SOCKET_PATH) -> dict[str, Any]:
    request = json.dumps(parse_command(arguments), separators=(",", ":")).encode() + b"\n"
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as connection:
        connection.settimeout(1800)
        connection.connect(socket_path)
        connection.sendall(request)
        response = bytearray()
        while len(response) <= 8192:
            chunk = connection.recv(1024)
            if not chunk:
                break
            response.extend(chunk)
            if b"\n" in chunk:
                break
    if not response.endswith(b"\n") or len(response) > 8192:
        raise RuntimeError("deployment controller returned an invalid response")
    result = json.loads(response[:-1].decode("utf-8"))
    if type(result) is not dict or set(result) - {"ok", "result", "error", "recovery"}:
        raise RuntimeError("deployment controller returned an unexpected response")
    return result


def main() -> int:
    try:
        original_command = __import__("os").environ.get("SSH_ORIGINAL_COMMAND")
        if original_command is not None:
            if any(ord(character) < 32 or character in ";&|><`$" for character in original_command):
                raise ValueError("shell syntax is not allowed in deployment requests")
            arguments = shlex.split(original_command, posix=True)
        else:
            arguments = sys.argv[1:]
        result = execute(arguments)
    except Exception as error:
        print(str(error), file=sys.stderr)
        return 2
    print(json.dumps(result, indent=2, sort_keys=True))
    return 0 if result.get("ok") else 1


if __name__ == "__main__":
    raise SystemExit(main())
