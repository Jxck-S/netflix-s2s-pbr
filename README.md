# netflix-s2s-pbr

**Route Netflix out another site's internet connection over a site-to-site VPN, so devices at a second location pass the Netflix Household check.**

![Overview: Site B sends only Netflix app/account traffic through a VPN tunnel to Site A, so Netflix sees the household's IP. Everything else, including the video stream, uses Site B's own internet.](docs/overview.svg)

## Why: one Netflix subscription, more than one place you live

Netflix ties an account to one **Netflix Household**: the internet connection where the account's main
TV lives. Netflix says it works this out from IP addresses, device IDs and account activity. A TV on a
different connection gets *"This TV isn't part of the Netflix Household for this account"*, with
verification codes, temporary access, or a paid extra member as the ways around it.

That doesn't fit many real setups:

- a **second home**: a vacation place, a cabin, a split week between two houses
- **family**: your parents' house, or a kid at college, on the subscription you already pay for
- a **travel router** (GL.iNet and similar) you plug in at hotels or Airbnbs, with a WireGuard tunnel back home
- a **homelab with two sites** already joined by a site-to-site VPN

If those places already share a network over a VPN, you can make Netflix see them as one connection.
**Site A is your Netflix Household** (set from the main TV there). **Site B is the other location**: it
sends Netflix's account, login and UI traffic out Site A's internet, so to Netflix the TV appears to be
at home.

**Nothing changes at Site A.** Its own TVs and devices keep using Netflix as normal, on their own
connection. Site A just also forwards Site B's small Netflix app and account traffic, a few kilobits
per second, so it costs almost nothing in bandwidth.

**Why not just send all of Site B's traffic through the VPN?**
- **Only the small stuff crosses the tunnel.** Netflix's video comes from its own CDN (`nflxvideo.net`, Open
  Connect), which this setup leaves on Site B's local connection. The stream stays full quality and
  doesn't eat Site A's upload. Only API/UI calls, a few kilobits, go through the tunnel.
- **Nothing else changes.** Everything else at Site B (gaming, work, other streaming) keeps its local
  connection, latency and IP.
- **It's a residential IP.** Commercial VPN providers' IPs are commonly blocked by Netflix. Your own
  home connection is just a home connection.

**Downsides and what can break**
- **Netflix can add or change domains.** The list is six domain suffixes. If Netflix moves account or
  household checks to a new domain, that traffic goes out Site B until you add it, and Site B gets the
  household prompt again.
- **IPs change constantly.** Netflix's names resolve to a rotating mix of cloud (AWS) addresses and
  Netflix's own servers. The hook learns new ones on every
  lookup, but a device that cached a DNS answer, or uses its own DNS or DNS-over-HTTPS, can reach a
  Netflix IP the firewall hasn't learned yet.
- **Netflix may be able to see the split.** Netflix picks which video servers to use from the IP the
  *API* request came from (Site A), but the video is then fetched from Site B's IP. A mismatch
  between where the app says it is and where the video goes is something Netflix could detect. I
  haven't seen evidence that it does, but this repo can't rule it out. See [Video traffic](#video-traffic-nflxvideonet).
- **Video may not come from the best server.** For the same reason, Netflix may send Site B to video
  servers chosen for Site A's ISP. Some of those may refuse Site B's IP, so the app falls back to others.
  Playback should still work, maybe from a farther server.

**Why not route by device instead?** The usual approach is a separate streaming VLAN, or a list of the
TVs' IPs, sent through the tunnel. Both are clumsy:
- **It sends all of that device's traffic,** including the Netflix video itself, YouTube, other apps,
  and firmware updates. All of it rides the tunnel and Site A's upload, though only Netflix needed to.
- **It doesn't cover every device.** Netflix on a phone, laptop, tablet or a friend's device on the
  main LAN goes out the local connection. A new streaming stick isn't on the list until you add it.
- **It's extra upkeep:** DHCP reservations, a separate SSID or VLAN, and moving devices between networks.

Routing by **domain** avoids all three. Any device on the LAN gets it automatically, and only the
Netflix traffic that matters crosses the tunnel.

The same pattern works for other services that care which network you're on; only the domain list changes.

## What this repo does

A homelab write-up: send Netflix's API/UI traffic from **Site B** out through **Site A**'s internet
connection over an existing WireGuard site-to-site tunnel, while the video stream itself stays local.
Everything else at Site B keeps using its own WAN. Works on IPv4 **and** IPv6.

I built it with **pfSense** at Site B (the side that decides what gets routed) and **OPNsense** at Site A
(the side traffic exits from). The idea is not tied to either. See [docs/other-platforms.md](docs/other-platforms.md)
for OPNsense, OpenWrt/GL.iNet, Ubiquiti (UniFi, EdgeRouter), Linux and MikroTik equivalents.

![Diagram: DNS learning loop on Site B fills pf tables; Netflix traffic is route-to'd over WireGuard to Site A and NATed out WAN A; everything else uses WAN B](docs/diagram.svg)

All addresses in this repo are examples: Site B LAN `192.168.1.0/24`, tunnel `10.99.0.1`/`.2` and `fd00:99::1`/`::2`.

## What each side needs to be

**The exit side (Site A) doesn't have to be a router.** It only has to be *something on the household's
network* that accepts the tunnel and forwards the traffic out with NAT. For example:
- the household's router (what I used: OPNsense)
- a **PiVPN** / plain WireGuard server on a Raspberry Pi or any always-on Linux box
- a **Tailscale (or Headscale) exit node** on a mini PC, NAS, Apple TV or old laptop
- anything else that lands you on that network: a VM, a container, an IPsec or OpenVPN server

If the exit device can't do IPv6, block `NETFLIX_V6` at Site B instead of routing it. Clients then
fall back to IPv4 rather than leaking v6 out the local connection. For a Tailscale exit node, check how
your router's Tailscale client works: you want the exit node usable as a **gateway** for the PBR rule,
not installed as everyone's default route.

**The initiating side (Site B) should be the router.** That's where the DNS hook and the PBR rule
live, and it's the only place that sees every device's DNS and traffic. Being on the router is what
makes it cover the whole LAN, as covered in "Why not route by device instead?" above.

You *could* run a VPN client on just the one TV or phone instead. But then you're back to per-device
setup, and many TVs and streaming sticks can't run one at all. And phones and TVs tell apps when a
VPN is active, so a streaming app can see it and may refuse to play or treat the device differently.
Done on the router, the devices have no VPN running: they just see a normal network.

## The idea in one paragraph

You can't route by domain name: packets only carry IP addresses, and Netflix's names point at a changing
mix of cloud IPs and Netflix's own servers. So the firewall **learns the IPs from DNS**. Every time a LAN device looks up
a Netflix name through the firewall's resolver, a small hook copies the answer's IPs into a firewall
table. A policy-routing rule at the top of the LAN says "destination in that table → send it to the
tunnel gateway instead of the default route." Site A just accepts the traffic and NATs it out its WAN.

## Which domains

```
netflix.com  netflix.net  nflxext.com  nflxso.net  nflximg.com  nflximg.net   (and every subdomain)
```

`nflxvideo.net` (the video CDN, Open Connect) is deliberately **left out**, so the heavy video stream
stays on Site B's own connection and only the small API/UI traffic crosses the tunnel. To track other
domains, edit `SUFFIXES` in both `pfsense/nflxhook.py` and `pfsense/nflx-pfd.py`.

**What ends up in the list.** In practice, most learned IPs are Netflix's **artwork and image servers**
(`occ-*.nflxso.net`). They run on Netflix's own Open Connect network (AS2906), the same servers that deliver
video, but they only serve small images. The part that matters for the household check, the account and
app-startup API (for example `appboot.*.netflix.com`), runs on **AWS**. Routing by domain picks up both and
leaves the video behind.

**Why not just route Netflix's IP ranges (its ASN, AS2906)?** It's the obvious first try, and it fails
both ways:
- **It misses the part that matters.** The account and app-startup API runs on Amazon's cloud, not on
  Netflix's own network, so those calls still leave from the local connection and the household check still
  sees the wrong location. Adding Amazon's ranges isn't an option either: that would send half the internet
  through the tunnel.
- **It catches what you don't want.** Netflix's own network is mostly video servers, and the artwork servers
  even share address ranges with them, so the whole video stream would cross the tunnel.

Only the DNS names tell the account traffic apart, which is why this setup learns the IPs from DNS.

### Video traffic (`nflxvideo.net`)

You *can* send the video through the tunnel too: add `nflxvideo.net` to `SUFFIXES` in both Python files.
Here's what I found about how Netflix's video CDN (Open Connect) works:

- **The API picks the video servers.** When you hit play, Netflix's servers choose a ranked list of
  Open Connect Appliances (OCAs) based on the **public IP the request came from** and return URLs for
  them. The app tries them in order.
- **Many OCAs sit inside ISPs' networks** ("embedded" OCAs) and only serve the IP ranges that ISP
  announces to them over BGP. Others sit at internet exchanges under Netflix's own AS2906.
- So with only the API routed, Netflix picks servers for **Site A's** IP while the video is fetched
  from **Site B's** IP. That's the mismatch described under "Downsides" above.

Routing `nflxvideo.net` too makes everything consistent: Site A's IP asks, and Site A's IP fetches. The
costs:

- **Bandwidth.** The full stream (several Mbps for HD, around 15 Mbps or more for 4K) uses Site A's
  **upload** and goes through the tunnel twice over the internet. A slow Site A upload means buffering
  or lower quality at Site B.
- **More IPs, but the hook handles them.** Video servers have per-server hostnames (for example
  `ipv4-c001-xxx001-ix.1.oca.nflxvideo.net`) that resolve to many addresses that change often. That's
  why static lists and FQDN aliases fail for video, as reported on the Netgate and OpenWrt forums.
  This repo learns IPs from the client's own lookups, so it handles them as well as it handles the API.
- **Add Netflix's ASN as well, not instead.** If you route video, also put Netflix's AS2906 prefixes in
  the same table (pfBlockerNG on pfSense, or an ASN alias on OPNsense, can keep that list up to date). That catches
  video servers reached without a DNS lookup. It does **not** cover embedded OCAs, which use the ISP's own
  addresses. Once your API traffic exits Site A, Netflix will often steer you to the OCAs inside **Site A's ISP**,
  so you still need `nflxvideo.net` in the domain list to catch those.
- **Untested here.** I only route the API. If an app ever connects to a video server by raw IP without
  a DNS lookup, the hook won't see it. I haven't confirmed whether Netflix apps do that. The AS2906 list
  above covers that case for Netflix's own servers, but not for embedded ones.
- **Only add AS2906 if you're routing video.** In the default API-only setup, leave it out: most of
  AS2906 is video servers, so it would pull video through the tunnel. The artwork servers you do want
  from AS2906 are already caught by their DNS names.

Sources: [Netflix Open Connect overview (PDF)](https://openconnect.netflix.com/Open-Connect-Overview.pdf),
[APNIC: Netflix content distribution through Open Connect](https://blog.apnic.net/2018/06/20/netflix-content-distribution-through-open-connect/),
[Open Connect partner help: steering and BGP](https://openconnect.zendesk.com/hc/en-us/articles/360035533071),
[Netgate forum on rotating OCA hostnames](https://forum.netgate.com/post/705897),
[OpenWrt forum: nflxvideo.net subdomains](https://forum.openwrt.org/t/bypass-for-netflix-sub-domains-not-working/97225).

## How it works

### 1. The DNS learning loop (green in the diagram)

1. A TV asks Site B's Unbound for `api.netflix.com`.
2. Unbound passes every lookup through a chain of modules: `python → validator (DNSSEC) → iterator`.
   [`nflxhook.py`](pfsense/nflxhook.py) sits first, so it sees the **final, DNSSEC-checked** answer on the way back.
   If the name (or anything in its CNAME chain) is one of the domains, it sends one line per IP over UDP
   to `127.0.0.1:5359`, e.g. `A 203.0.113.7 www.netflix.com`.
   - It **never edits the answer**: no spoofing, DNSSEC untouched, the client gets exactly what it would anyway.
   - The send is fire-and-forget. If the daemon is down, DNS is not slowed or broken.
   - Answers marked bogus by DNSSEC are ignored.
3. [`nflx-pfd.py`](pfsense/nflx-pfd.py), a small root daemon, re-checks every message: right format,
   name really is one of the domains, IP is **public** (private, loopback, link-local, ULA and multicast are
   rejected, so a DNS answer can never drag management traffic into the tunnel). New IPs go straight in
   with `pfctl -t NETFLIX_V4 -T add <ip>`.
4. Housekeeping every 60 s: IPs not seen for **3 days** expire, the table files are rewritten, and the
   file contents are re-added to pf.

**Why two pieces?** Unbound runs as an unprivileged user in a chroot and can't touch pf. The hook
only reads and sends; the root daemon is the only thing that changes the firewall.

**Why the tables survive reloads.** pfSense empties ordinary tables on every filter reload. So
`NETFLIX_V4`/`NETFLIX_V6` are **URL-table aliases** whose backing files
(`/var/db/aliastables/NETFLIX_V*.txt`) the daemon keeps fresh. pfSense reloads them from disk and never
needs to fetch the placeholder URL.

### 2. The routing rule (blue)

Two rules at the top of Site B's LAN:

```
pass in quick on LAN route-to (tun_wg1 10.99.0.2)  inet  from LAN to <NETFLIX_V4>
pass in quick on LAN route-to (tun_wg1 fd00:99::2) inet6 from LAN to <NETFLIX_V6>
```

- `quick`: first match wins, which is why they sit at the top.
- `route-to`: ignore the routing table (default = WAN B) and hand the packet to the tunnel gateway.
- The decision is made when a connection **starts**; pf keeps it for the life of the connection.
  A newly learned IP affects new connections only.

**IPv6 needs NAT on both ends.** Site A doesn't route Site B's ISP prefix back over the tunnel, so
Site B NATs v6 sources to its tunnel ULA (`fd00:99::1`), and Site A NATs that out WAN A. IPv4 keeps
the real LAN source, because Site A already routes `192.168.1.0/24` back over the existing S2S. Doing
v6 matters: a dual-stack TV would otherwise just use IPv6 out WAN B and the v4 routing would be pointless.

**WireGuard needs `0.0.0.0/0` and `::/0` in Site A's peer AllowedIPs on Site B**, or WireGuard
drops packets to destinations it doesn't know. pfSense's WireGuard package does **not** install routes for
AllowedIPs, so this doesn't change the default route. (On Linux with `wg-quick`, use `Table = off`.)

### 3. Failure behavior

pfSense monitors the tunnel gateways. If one goes down, pfSense rebuilds the rules **without** the
`route-to`, so matching traffic falls back to WAN B (**fail-open**). If you'd rather it fail closed,
add a block rule for the aliases right below the PBR rules.

## Let an AI agent set it up

I didn't do this by hand. An AI coding agent (Claude Code) built my whole setup over SSH to both
firewalls: it read the existing config, wrote the hook and daemon, made the changes in stages,
verified each one, and fixed the gateway-monitor problem it caused along the way. This repo is
cleaned up from that session.

You can do the same. The agent needs:

- **Admin shell access to both ends.** SSH with a user that can `sudo` (or root), or the firewall's API.
  If the site-to-site tunnel isn't up yet, give it a **direct** way to reach each firewall
  separately, for example SSH to each one's management address from a machine that can reach both. It
  can then build the tunnel too, not just the routing on top of it.
- **A description of your setup:** which site is the Netflix Household (exit) and which is the other
  location, what each end runs, LAN subnets, whether each ISP gives you IPv6, and whether a tunnel
  already exists.
- **A way back in if something goes wrong,** especially at the far site: console, out-of-band access,
  or someone on site. Ask it to back up configs first, work in stages, and arm an auto-undo timer on the
  remote end (see the tip under Site A below).

It doesn't have to copy this repo's platforms. Point it at this README and
[docs/other-platforms.md](docs/other-platforms.md) and it can map the same four parts (tunnel, domain → IP
list, policy rule, exit NAT) onto what you run: OPNsense or OpenWrt as the policy side, a Pi or Tailscale exit
node as the exit, a GL.iNet travel router, and so on. Review what it plans before it applies changes.

A starting prompt:

```
Read this repo's README and docs/. Set up Netflix policy routing between my two sites.
Exit side (Netflix Household): <platform>, reachable at <how>. Policy side: <platform>, reachable at <how>.
LANs: <subnets>. IPv6 at each site: <yes/no>. Existing tunnel: <none / WireGuard / ...>.
Inspect both ends and propose a plan before changing anything. Back up configs first, work in stages
with verification and rollback after each, never cut off my access to the remote end, and don't
change DNS answers. Route both IPv4 and IPv6. Keep nflxvideo.net on the local connection.
```

## Setup

> Back up both configs first. Do it in stages and verify after each. Keep a second way in
> (console / out-of-band) in case you lock yourself out of the far site.

**Before you start:** a working WireGuard S2S between the sites with an IPv4 gateway on Site B pointing
at Site A's tunnel address, and Site B's clients using Site B's Unbound for DNS.

### Site A (OPNsense, exit side)

GUI version:
1. **VPN → WireGuard → Instances:** add `fd00:99::2/64` to the tunnel address.
   **Peers → Site B:** add `fd00:99::1/128` to allowed IPs.
2. **Firewall → Rules → (WG interface):** pass IPv6 from `fd00:99::/64` to any.
   (The automatic WireGuard group rule may be IPv4-only.)
3. **Firewall → NAT → Outbound** (hybrid mode): `192.168.1.0/24` → WAN address (IPv4), and
   `fd00:99::/64` → WAN address (IPv6).

Scripted version: [`opnsense/exit-side.php`](opnsense/exit-side.php).

Applying WireGuard changes without dropping the tunnel:
```sh
configctl template reload OPNsense/Wireguard
wg syncconf wg0 /usr/local/etc/wireguard/wg0.conf
```
`configctl wireguard configure` alone did nothing for me, and restarting the instance blips the tunnel.

**Tip for the remote end:** arm an auto-undo before changing it, and cancel it once you're back in:
```sh
cp /conf/config.xml /conf/config.xml.bak-nflx
daemon -f sh -c 'sleep 300; [ -f /tmp/nflx.ok ] || { cp /conf/config.xml.bak-nflx /conf/config.xml; configctl wireguard restart; configctl filter reload; }'
# ...make changes, check you can still reach it...
touch /tmp/nflx.ok
```

### Site B (pfSense, policy side)

Copy the `pfsense/` folder over, edit the values at the top of `setup.php` and `rollback.php`, then as root:

```sh
cp /cf/conf/config.xml /cf/conf/config.xml.bak-nflx
php -f setup.php tunnel6   # tunnel IPv6, MSS clamp, v6 gateway, NAT66 into the tunnel
sh install.sh              # hook + daemon + aliases + Unbound module (auto-disables if DNS breaks)
php -f setup.php rules     # peer 0/0 + ::/0 and the two PBR rules
```

GUI equivalents: Interfaces → (WG) IPv6 static + MSS; System → Routing → Gateways; Firewall → NAT →
Outbound (hybrid) LAN IPv6 → WG interface address; Services → DNS Resolver → Python Module
(`nflxhook`, pre-validator); Firewall → Rules → LAN with Advanced → Gateway.

## Verify

On Site B:
```sh
wg show                                         # recent handshake
pfSsh.php playback gatewaystatus                # both tunnel gateways online
drill www.netflix.com @127.0.0.1                # trigger a lookup
pfctl -t NETFLIX_V4 -T show; pfctl -t NETFLIX_V6 -T show
clog -f /var/log/system.log | grep nflx-pfd     # "add 203.0.113.7 (www.netflix.com)"
pfctl -vvsr | grep -A3 NETFLIX                  # rule counters going up
```
From a LAN client, compare egress IPs: a Netflix-domain connection should leave from Site A's public
IP on both v4 and v6, while `curl -4 ifconfig.co` / `curl -6 ifconfig.co` still show Site B's.
`drill -D` should still show validated (`ad`) answers.

## Rollback

```sh
php -f /usr/local/share/nflx/rollback.php pbr   # instant kill switch: rules + 0/0 gone
php -f /usr/local/share/nflx/rollback.php all   # remove everything on Site B
```
Site A: restore `/conf/config.xml.bak-nflx` or delete the three `[nflx]` rules.

## Gotchas I hit

- **Unbound pythonmod `rk.type` is in network byte order.** Comparing it to `RR_TYPE_A` never matches.
  Use `rr.rk.type_str == 'A'`.
- **pfSense: syncing a WireGuard tunnel can kill gateway monitoring.** `wg_tunnel_sync()` restarted
  dpinger while the tunnel was mid-reconfigure, and every gateway on that tunnel silently dropped out of
  Gateway Status. Traffic kept flowing, but failover was blind. After any WG apply, run
  `setup_gateways_monitor()` and check `pfSsh.php playback gatewaystatus`. The scripts here do.
- **Clients that bypass your DNS** (hard-coded 8.8.8.8, DNS-over-HTTPS) never feed the hook. Redirect or
  block outside DNS / DoH if needed.
- **DNS caching on clients:** IPs only get learned when a lookup reaches Unbound. If something is already
  cached on the device, wait for the TTL or restart the app.
- **Existing connections stay put.** A connection opened over WAN B before its IP was learned keeps using WAN B.

## Why Python? Could it be done without?

It's Unbound's only practical plug-in point short of compiling a C module, pfSense already ships Python and
an Unbound built with it, and the hook sees **exactly** the answers clients get (wildcards included). The
alternatives each have a catch; see [docs/other-platforms.md](docs/other-platforms.md#without-the-python-hook).

## Files

| File | Where it goes (Site B) | What it does |
|---|---|---|
| `pfsense/nflxhook.py` | `/usr/local/share/nflx/`, copied to `/var/unbound/` at start | Unbound module: reports matching A/AAAA answers |
| `pfsense/nflx-pfd.py` | `/usr/local/sbin/` | Root daemon: validates, fills pf tables, expires, persists |
| `pfsense/nflx_pfd.sh` | `/usr/local/etc/rc.d/` | Start/stop; pfSense runs `rc.d/*.sh` at boot |
| `pfsense/install.sh` | — | Installs the above, creates aliases, enables the module with a DNS self-test |
| `pfsense/setup.php` | `/usr/local/share/nflx/` | Staged config changes |
| `pfsense/rollback.php` | `/usr/local/share/nflx/` | `pbr` kill switch or `all` |
| `opnsense/exit-side.php` | — | Site A config (tunnel v6, pass rule, NAT/NAT66) |

Runtime state: `/var/db/aliastables/NETFLIX_V*.txt`, `/var/db/nflx-pfd.state`, syslog tag `nflx-pfd`.

Tested on pfSense CE 2.8.1 (WireGuard package, Python 3.11) and OPNsense 26.7.

## Disclaimer

This is a homelab networking write-up, provided as-is with no warranty. Always follow Netflix's
Terms of Use and household rules, and the terms of any other service you use this with. Respect your
ISP's terms, and only make changes on networks and devices you own or are allowed to manage.
Back up first; you are responsible for what you run.
