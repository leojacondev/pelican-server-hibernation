# Server Hibernation

![Release](https://img.shields.io/github/v/release/leojacondev/pelican-server-hibernation)
![License](https://img.shields.io/badge/license-MIT-blue)
![Pelican](https://img.shields.io/badge/Pelican%20Panel-1.0-2e8b57)
![PHP](https://img.shields.io/badge/PHP-8.2+-8892BF)
![Python](https://img.shields.io/badge/waker-Python%203.11+-3776AB)
![Docker](https://img.shields.io/badge/waker-Docker-2496ED)

Idle game servers go to sleep, and wake up when a player joins.

Server Hibernation is a plugin for [Pelican Panel](https://pelican.dev). It stops Minecraft Java servers once nobody
has played on them for a while, so they stop holding memory and CPU. Its small node agent, the **waker**, keeps
answering the sleeping server's address: players see a "sleeping" message in their server list, and the server starts
again the moment someone who could join it tries to.

- **Per-server idle time**: set in a new step when the server is created, on its edit page or in one list for all
  servers.
- **Nothing inside the server**: no files, no special egg, no changed startup command. Change the Minecraft version,
  the Java image or the egg and hibernation keeps working.
- **Honest panel**: a sleeping server shows as offline and its container is really stopped. Starting it from the
  panel always works.
- **Only its own sleep**: a server is woken only if the plugin put it to sleep. Stop a server by hand (or let it
  crash) and it stays off until someone starts it; start a sleeping server by hand and it simply runs.
- **Only players who could join can wake it**: the same rules the server applies on login. Official accounts only on
  online-mode servers (verified with Mojang, so nobody can borrow a name), bans by UUID or name (expired bans do not
  count), IP bans and the whitelist when it is on (ops get past it).

## How it works

```mermaid
sequenceDiagram
    participant P as Player
    participant W as Waker (node)
    participant N as Panel + plugin
    participant S as Minecraft server

    Note over N,S: Empty for its idle minutes
    N->>S: stop (through Wings)
    W->>W: redirect the game port to itself
    P->>W: server list
    W-->>P: "Server sleeping, join to wake it up"
    P->>W: join as Steve
    W->>P: encryption request (online-mode)
    P->>W: session confirmed by Mojang
    W->>N: wake? (Steve, verified UUID)
    N->>N: could Steve join? (bans, IP bans, whitelist)
    N->>S: start (through Wings)
    W-->>P: "Starting, join again in ~20 s"
    S-->>W: answers on its port
    W->>W: remove the redirect
    P->>S: join
```

While a server sleeps, a NAT rule on the node redirects its game port to the waker. The port itself is never bound,
so the panel can start the server at any time; the waker removes the rule as soon as the server answers.

Without a waker the plugin still puts servers to sleep, and they are started from the panel as usual.

## Screenshots

**Hibernation → Servers**: every Minecraft Java server, its state (asleep, running, off), idle minutes editable in
place, when it became empty and when it last slept.

![Servers](docs/images/servers.png)

**Hibernation → Settings**: defaults, and the messages players see while a server sleeps (Minecraft `§` colour codes
work).

![Settings](docs/images/settings.png)

**Hibernation → Wakers**: the agent of each node, with a one-time deploy command.

![Wakers](docs/images/wakers.png)

**Deploy** creates a token for the node and shows the install command once:

![Deploy command](docs/images/waker-deploy.png)

**Creating and editing a server**: a Hibernation step in the creation wizard and a Hibernation tab on the edit page.

![Create step](docs/images/create-step.png)
![Edit tab](docs/images/edit-tab.png)

## Game support

| Game | Status |
| --- | --- |
| Minecraft Java (Vanilla, Paper, Purpur, Fabric, Forge, NeoForge, modpacks) | **Supported** |
| Proxies (Velocity, BungeeCord, Waterfall) | Not handled |
| Minecraft Bedrock, other games | Not yet |

A server is handled when its egg declares the `srv-minecraft` or `eula` feature, as the Minecraft Java eggs do.
Players are counted with the Server List Ping, the same request the game's server list makes, so no server plugin or
RCON is needed.

## Requirements

- Pelican Panel 1.0 (tested on v1.0.0-rc.4), with its scheduler and queue worker running. The official Docker image
  runs both.
- For the waker: Docker on the node (already required by Wings), Linux with iptables (nf_tables or legacy).

## Installation

### 1. The plugin

Install it from the [Pelican Hub](https://hub.pelican.dev), or download `server-hibernation-<version>.zip` from the
[releases](https://github.com/leojacondev/pelican-server-hibernation/releases) and import it in **Admin → Plugins**,
or unpack it into the panel's `plugins/server-hibernation/` directory and run:

```bash
php artisan p:plugin:install server-hibernation
```

The migrations create the plugin's tables. A **Hibernation** section appears in the admin area.

### 2. Settings

**Admin → Hibernation → Settings**: the default idle minutes for new servers, the minimum uptime, the force-stop
delay and the messages. Then set the idle minutes of existing servers in **Hibernation → Servers** (0 keeps a server
always on).

### 3. A waker on each node

**Admin → Hibernation → Wakers → Deploy** on the node. The panel creates a token for that node and shows the command
once (deploying again issues a new token and stops the old one from working). The image is pinned by digest, so what
a node runs cannot change even if a tag is moved:

```bash
sudo install -d -m 700 /etc/pelican-hibernation-waker
printf 'PANEL_URL=%s\nWAKER_TOKEN=%s\n' 'https://panel.example.com' 'phw_1.…' | sudo tee /etc/pelican-hibernation-waker/env >/dev/null
sudo chmod 600 /etc/pelican-hibernation-waker/env
sudo docker run -d --name pelican-hibernation-waker --restart unless-stopped \
  --network host --cap-drop ALL --cap-add NET_ADMIN \
  --security-opt no-new-privileges --read-only --tmpfs /run --tmpfs /tmp \
  --env-file /etc/pelican-hibernation-waker/env \
  -v pelican-hibernation-waker:/data \
  ghcr.io/leojacondev/pelican-hibernation-waker:0.2.2@sha256:3ba261a60985decb6f142a5a85c24493cb8d19c289fa7453a2458b7904712462
```

Within a few seconds the node shows **Online** on the Wakers page.

### 4. Firewall

Allow inbound TCP on each game port **+ 10000** on the node (for example 35565 for 25565). The waker only receives
traffic there while a server sleeps.

## Configuration

### Plugin (Admin → Hibernation → Settings)

| Setting | Default | |
| --- | --- | --- |
| Default idle minutes | 0 (off) | Starting value on new servers and the value for servers that never had one |
| Minimum uptime | 5 min | A server is never put to sleep before it has been up this long |
| Force stop after | 90 s | If a server ignores the stop, its world is saved (`save-all flush`) and it is killed |
| Server list text while sleeping / starting | | Up to two lines, `§` colour codes allowed |
| Message to a player who woke the server | | `:seconds` becomes the expected start time, learned from the last starts |
| Message to a player who cannot join | | Not an official account (online mode), banned, IP banned, not whitelisted. The reason is not shown |

### Waker (environment)

| Variable | Default | |
| --- | --- | --- |
| `PANEL_URL` | | Panel address (https) |
| `WAKER_TOKEN` | | Node token from the Wakers page |
| `PORT_OFFSET` | `10000` | Where sleeping ports are redirected |
| `POLL_SECONDS` | `5` | How often the panel is asked for the node's servers |
| `SESSION_SERVER` | `https://sessionserver.mojang.com` | Where online-mode players are verified |

## Activity log

| Event | When |
| --- | --- |
| `server:hibernation.sleep` | the plugin stopped an empty server |
| `server:hibernation.wake` | a player woke a server (name, UUID when verified, IP) |
| `server:hibernation.wake-denied` | someone who cannot join tried, with the reason: `not_verified`, `banned`, `ip_banned`, `not_whitelisted` (once per player every 10 minutes) |

## Commands

The plugin registers its check with the panel's scheduler, so only the standard cron entry is needed.

```bash
php artisan p:hibernation:check            # what the scheduler runs every minute
php artisan p:hibernation:check --dry-run  # report which servers would be stopped
```

## Security

Waker tokens are per node, stored hashed and shown once. The waker can only list its own node's servers and ask for
one of them to be started. It runs with every capability dropped except `NET_ADMIN`, on a read-only filesystem.
Design, review findings and accepted risks are in [SECURITY.md](SECURITY.md).

## Development

```text
plugin.json, src/, lang/,   the Pelican plugin (PHP, Filament), at the root as the Pelican Hub expects
database/, config/
waker/pelican_waker/          the node agent (Python; `cryptography` for the Mojang handshake)
waker/tests/                  agent tests
docs/images/                  screenshots
.github/workflows/            release: tests, plugin zip, waker image
```

Releasing: a waker change is published first with a `waker-v1.2.3` tag (`.github/workflows/waker.yml`, which prints
the image digest); pin that digest as `waker_image` in `config/server-hibernation.php`, then tag the plugin `v1.2.3`
(`release.yml` checks that the pinned image exists before it builds the release).

```bash
# plugin: syntax check
find src lang database config -name '*.php' -exec php -l {} \;

# waker: tests and image
cd waker
python -m unittest discover -s tests -t .
docker build -t pelican-hibernation-waker:dev .
```

## Uninstall

1. Stop the waker on each node: `sudo docker rm -f pelican-hibernation-waker`. It removes its NAT rules on the way
   out.
2. Uninstall the plugin in **Admin → Plugins**. The rollback drops its tables.

## License

[MIT](LICENSE) © leojacondev
