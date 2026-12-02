# Doing this on other setups

Every version of this has the same four parts. Only the tools change.

| Part | This repo (pfSense → OPNsense) | What to look for elsewhere |
|---|---|---|
| **Tunnel** | WireGuard site-to-site, dual-stack | Any routed VPN: WireGuard, IPsec (VTI), OpenVPN, Tailscale/Headscale subnet router |
| **Domain → IP list** | Unbound python hook → pf tables | A resolver that can push answers into a firewall set |
| **Policy rule** | pf `route-to` on the LAN | Policy routing: fwmark + `ip rule`, mangle + routing table, rule gateway |
| **Exit** | Pass rule + NAT/NAT66 on Site A | Allow from the tunnel, masquerade out WAN |

The exit side is the easy part on any platform. The domain-to-IP step is what differs. Anything marked
*untested* below is from documentation, not from running it; check it on your version.

## Swap the roles: OPNsense as the policy side

The rule side is the same as pfSense (firewall rule with a gateway set, under Advanced). For the list:

- **Built-in:** a Host(s) alias with FQDNs. The firewall resolves them itself every few minutes. No
  wildcards, and its answers can differ from what clients got.
- **This repo's hook:** *untested.* OPNsense's Unbound blocklists already use the python module slot, so
  the hook would have to coexist with or be chained into that.

## OpenWrt (including GL.iNet travel routers)

Most travel routers (GL.iNet and similar) run OpenWrt underneath. Set up a WireGuard client back to
your home router (home acts as Site A), make sure LAN clients use the router's dnsmasq for DNS, and use
the setup below. Home needs the same exit-side setup as Site A: allow the tunnel, NAT out WAN.

*Untested.* dnsmasq 2.87+ can add resolved IPs to nftables sets natively, wildcards included:

```
nftset=/netflix.com/nflxext.com/nflxso.net/nflximg.com/nflximg.net/netflix.net/4#inet#fw4#nflx_v4,6#inet#fw4#nflx_v6
```

The `pbr` package wraps this ("domain-based policies" via dnsmasq nftset) and handles the marking and
routing table for a WireGuard interface. No custom code needed.

## Plain Linux router

- **dnsmasq:** same `nftset=` (or older `ipset=`) as OpenWrt.
- **Unbound:** has a built-in `ipset` module (Linux ipset only, not nftables sets).
- **Routing:** mark matching packets in nftables, then `ip rule add fwmark 0x1 table 100` and
  `ip route add default dev wg0 table 100` (plus the v6 equivalents).
- **WireGuard:** `AllowedIPs = 0.0.0.0/0, ::/0` with `Table = off` in wg-quick so it doesn't replace your
  default route.

## MikroTik RouterOS 7

*Untested.* RouterOS 7 can add resolved addresses to an address list from a static DNS FWD entry with
`match-subdomain=yes` and `address-list=`. Then: mangle `mark-routing` for `dst-address-list`, a routing
table whose default goes via the WireGuard peer, and masquerade on the far side.

## Ubiquiti UniFi gateways (UDM, UCG, UXG)

*Untested.* UniFi Network has this built in. Under **Settings → Policy Table → Route** (Network 9.4+;
older versions call it Traffic Routes), you can match **Domain Name** and send it through a **VPN client**
interface. Point a UniFi WireGuard VPN client at a WireGuard server at the household (the router, a Pi,
anything; see "What each side needs to be" in the README), and add the Netflix domains.

- Clients must use the UniFi gateway for DNS. If they use a Pi-hole or AdGuard instead, the domain route never
  sees their lookups unless those domains are forwarded to the gateway.
- I couldn't confirm whether a domain rule also matches its subdomains. Check, or list the subdomains you see.
- Policy routes over **Site Magic** site-to-site may not be supported. A WireGuard VPN client to the household
  is the safer path.

## Ubiquiti EdgeRouter (EdgeOS)

*Untested.* EdgeOS's DNS forwarding is dnsmasq, so the OpenWrt approach carries over:
`set service dns forwarding options ipset=/netflix.com/nflxext.com/.../NFLX` fills the firewall address-group
`NFLX`. A `firewall modify` rule then sets `modify table` for that group, and a static route in that table points
at the WireGuard interface. WireGuard itself comes from the community `wireguard-vyatta-ubnt` package.
EdgeOS is no longer actively developed, so check for firmware quirks.

## Without the Python hook

| Option | Catch |
|---|---|
| pfSense FQDN aliases (built in) | No wildcards; the firewall's own lookups may return different IPs than the client got |
| ASN list (e.g. AS2906 via pfBlockerNG) | AS2906 holds Netflix's artwork servers but also the whole video CDN, which this setup deliberately keeps local; the account/API side runs on AWS, outside it |
| Unbound `ipset` option | Linux only |
| dnsmasq `ipset=` on FreeBSD | dnsmasq can fill pf tables, but replacing Unbound means losing pfBlockerNG DNSBL and probably DNSSEC validation |
| Tail Unbound's reply log into `pfctl` | No code inside Unbound, but heavy logging and fragile parsing |
| Static IP list | Netflix doesn't publish one, and the cloud IPs behind its API change constantly |

The hook was the only option that handled wildcards, matched exactly what clients see, kept DNSSEC and
pfBlockerNG, and didn't replace anything already running.
