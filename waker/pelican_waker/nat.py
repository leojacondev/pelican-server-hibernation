"""NAT redirects of sleeping servers' game ports (iptables, nat table, PREROUTING).

Always called with an argument list, never through a shell. Every rule is tagged with a comment, so the waker can
find and remove exactly its own rules.
"""
import shlex
import subprocess

from .config import TAG


def _iptables(*args: str) -> subprocess.CompletedProcess:
    return subprocess.run(["iptables", "-w", "5", "-t", "nat", *args], capture_output=True, text=True)


class Redirect:
    """game port of one server -> the waker, while the server sleeps."""

    def __init__(self, ip: str | None, port: int, target_port: int, owner: str):
        dest = ["-d", f"{ip}/32"] if ip and ip not in ("0.0.0.0", "::") else []
        self.rule = ["PREROUTING", "-p", "tcp", *dest, "--dport", str(port),
                     "-m", "comment", "--comment", f"{TAG} {owner}",
                     "-j", "REDIRECT", "--to-ports", str(target_port)]

    def exists(self) -> bool:
        return _iptables("-C", *self.rule).returncode == 0

    def add(self) -> str | None:
        """Inserts the rule at the top (before Docker's own DNAT). Returns an error message, or None."""
        if self.exists():
            return None
        result = _iptables("-I", self.rule[0], "1", *self.rule[1:])
        if result.returncode != 0:
            return result.stderr.strip() or "iptables failed"
        return None

    def remove(self) -> None:
        while self.exists():
            _iptables("-D", *self.rule)


def remove_all() -> None:
    """Removes every rule the waker owns (left behind by a crash, or on shutdown)."""
    for line in _iptables("-S", "PREROUTING").stdout.splitlines():
        if line.startswith("-A ") and "--comment" in line and f"{TAG} " in line:
            _iptables("-D", *shlex.split(line)[1:])
