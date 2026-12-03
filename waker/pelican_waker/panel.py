"""Client of the plugin's waker API (/api/hibernation-waker), authenticated with the node token."""
import asyncio
import json
import urllib.request

from . import __version__


class Panel:
    def __init__(self, url: str, token: str):
        self.base = url.rstrip("/") + "/api/hibernation-waker"
        self.token = token

    def _request(self, method: str, path: str, body: dict | None = None) -> dict:
        request = urllib.request.Request(
            self.base + path, method=method,
            data=json.dumps(body).encode() if body is not None else None,
            headers={"Authorization": f"Bearer {self.token}", "Accept": "application/json",
                     "Content-Type": "application/json", "User-Agent": f"pelican-hibernation-waker/{__version__}",
                     "X-Waker-Version": __version__})
        with urllib.request.urlopen(request, timeout=15) as response:   # TLS certificates are always verified
            return json.loads(response.read() or b"{}")

    async def servers(self) -> dict:
        """{"messages": {...}, "servers": [{"uuid", "name", "ip", "port", "state"}, ...]} for this node."""
        return await asyncio.to_thread(self._request, "GET", "/servers")

    async def wake(self, uuid: str, player: str, ip: str | None, player_uuid: str | None = None,
                   verified: bool = False) -> str:
        """"starting", "denied", "not_sleeping"; raises on HTTP or network errors.

        verified: the name and player_uuid were confirmed by Mojang (online-mode servers)."""
        body = {"player": player, "ip": ip, "player_uuid": player_uuid, "verified": verified}
        answer = await asyncio.to_thread(self._request, "POST", f"/servers/{uuid}/wake", body)
        return str(answer.get("result", ""))
