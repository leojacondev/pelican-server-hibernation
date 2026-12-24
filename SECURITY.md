# Security

## Reporting

Please report vulnerabilities privately through GitHub's "Report a vulnerability" (Security tab) instead of a public
issue.

## Design

**Trust boundaries.** The panel is trusted. The waker is trusted only for its own node and only to ask for a start.
Players and the server software (which a server's user controls) are untrusted.

**Waker tokens.**
- One token per node, 64 random characters (`Str::random`, CSPRNG), format `phw_<node id>.<secret>`.
- Only its SHA-256 hash is stored and it is compared with `hash_equals`. It is shown once, at deploy.
- **Deploy** issues a new token, which revokes the previous one; **Revoke** deletes it.
- The deploy command writes the token to a root-only file (`/etc/pelican-hibernation-waker/env`, mode 600) and passes
  it with `--env-file`, keeping it out of `docker inspect` and shell history.

**Waker API** (`/api/hibernation-waker`), no session or cookies, bearer token only, rate limited (240/min, wake
30/min):
- `GET /servers` returns only the servers of the token's node that have hibernation on: name, address, state and the
  messages to show. No player data.
- `POST /servers/{uuid}/wake` starts one of those servers, and only when:
  - it is offline;
  - the player name is a valid Minecraft name;
  - the panel finds that the player could join, using the server's own files: an account verified with Mojang when
    online-mode is on, not banned by UUID or name (active bans only), address not banned, and on the whitelist or an
    op when the whitelist is on.
- A server can be started at most once every 30 seconds. The waker never receives the server's player lists.

**Player verification.** On online-mode servers the waker performs the login handshake of a Minecraft server: an
encryption request with a per-process RSA key, then Mojang's `hasJoined` check of the session. Only then are the
player's name and UUID trusted, and bans and the whitelist are matched by UUID. The final message is sent encrypted
(AES/CFB8), as the client expects. The player's name is sent to Mojang's session server, as any Minecraft server does.

**Waker image.** The deploy command pins the image by digest (`repository:tag@sha256:…`, set in
`config/server-hibernation.php`), so a moved or overwritten tag cannot change what a node runs. The release workflow
refuses to publish a plugin whose pinned image does not exist in the registry.

**Waker on the node.**
- Runs with `--cap-drop ALL --cap-add NET_ADMIN`, `no-new-privileges`, a read-only root filesystem and tmpfs for
  `/run` and `/tmp`.
- `network_mode host` and NET_ADMIN are needed to add the NAT redirect and listen on the node's addresses.
- Every value from the panel is validated before it reaches iptables: UUID format, IP address and port range.
  iptables is called with an argument list, never a shell. Rules are tagged and all removed on exit.
- Client handling:
  - packets are capped at 2 KB, with a 5-second timeout per packet;
  - at most 256 concurrent clients;
  - at most 20 connections per IP per 10 seconds.
- The panel URL is expected to be https; the waker warns when it is not and always verifies TLS certificates.

**Panel side.**
- Every admin page requires a root admin.
- Inputs are validated: idle minutes 0 to 10080; message length limits.
- The player count uses xpaw/php-minecraft-query (as the official Player Counter plugin does), with a 2-second
  deadline and no SRV lookup, because the server software is controlled by its user. The plugin itself opens no
  sockets or files.
- The force stop only sends a fixed `save-all flush`, and only to a server still marked asleep and up since before the
  hibernation stop: a server started after it (by a player through a waker, an admin, or outside the panel) is never
  killed.
- Allocations on every address (`0.0.0.0` / `::`) are probed at the node (allocation alias or node address), never at
  the panel's own loopback.

## Review

Findings of the internal review and what was done:

| # | Severity | Finding | Status |
| --- | --- | --- | --- |
| 1 | High | The panel's player-count probe trusted the length sent by the game server; a modified server could make the panel read an unbounded reply | Mitigated: the probe now uses xpaw/php-minecraft-query with a 2-second deadline, so a reply is bounded by what arrives in that time and PHP's memory limit |
| 2 | Medium | The deploy command put the token on the command line (`docker inspect`, shell history) | Fixed: root-only env file + `--env-file` |
| 3 | Medium | The waker container had more privileges than needed | Fixed: all capabilities dropped except NET_ADMIN, read-only rootfs, no-new-privileges |
| 4 | Low | Denied wake attempts could fill the activity log | Fixed: one entry per server and player every 10 minutes |
| 5 | Low | The waker used panel-provided address, port and UUID in iptables arguments without validation | Fixed: validated before use (argument list, no shell, was not exploitable through a shell) |
| 6 | Low | The replies told a client whether a name was whitelisted | Fixed: one generic "cannot join" message for every reason; the reason is only in the activity log |
| 7 | Medium | The joining name was trusted: anyone (or a cracked client) could claim a whitelisted name and start the server | Fixed on online-mode servers: accounts are verified with Mojang and matched by UUID. Offline-mode servers accept unverified names, exactly as the server itself does |
| 8 | Low | Players who could not join (banned, IP banned, cracked on an online-mode server) could still wake a server | Fixed: the wake check mirrors the server's own login checks. The game version is deliberately not checked (ViaVersion and similar plugins) |
| 9 | High | (Hub review of 0.2.1) The force stop could kill a server that a player or an admin started within its delay | Fixed in 0.2.2 (the asleep flag) and 0.2.3 (also skips any container started after the hibernation stop) |
| 10 | Low | (Hub review) The waker image was referenced by a tag that can move | Fixed in 0.2.3: pinned by digest |
| 11 | Medium | 0.2.3 dropped the Wakers page's root-admin check by mistake: an admin with the panel's node permissions could issue or revoke waker tokens | Fixed in 0.2.4: root admin only again |

Tested: no token, wrong token, another node's token → 401; unknown or malformed UUID → 404; invalid player name or IP
→ 422; admin pages without a session → redirect to login.
