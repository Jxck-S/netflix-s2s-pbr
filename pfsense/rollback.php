<?php
/*
 * Undo on Site B (pfSense).
 *   php -f rollback.php pbr   # kill switch: remove the [nflx] LAN rules and the peer's 0/0, ::/0
 *   php -f rollback.php all   # also: Unbound hook, daemon, aliases, v6 gateway, NAT66, tunnel IPv6
 * Use the same values as setup.php.
 */
require_once("config.inc"); require_once("functions.inc"); require_once("filter.inc"); require_once("interfaces.inc");
require_once("gwlb.inc"); require_once("services.inc"); require_once("unbound.inc");
require_once("/usr/local/pkg/wireguard/includes/wg.inc");

// ---- edit me (same as setup.php) --------------------------------------------
$WG_IF       = 'opt8';
$WG_TUN      = 'tun_wg1';
$PEER_PUBKEY = 'SITE_A_PUBLIC_KEY_BASE64=';
$LOCAL_V6    = 'fd00:99::1';
$REMOTE_V6   = 'fd00:99::2';
$GW_V6       = 'SITE_A_V6';
// -----------------------------------------------------------------------------

$mode = $argv[1] ?? 'pbr';
$all = $mode === 'all';
$tagged = fn($x) => str_starts_with($x['descr'] ?? '', '[nflx]');

config_set_path('filter/rule', array_values(array_filter(config_get_path('filter/rule', []), fn($r) => !$tagged($r))));
foreach (config_get_path('installedpackages/wireguard/peers/item', []) as $i => $p) {
  if ($p['publickey'] !== $PEER_PUBKEY) continue;
  $rows = array_values(array_filter($p['allowedips']['row'] ?? [],
    fn($r) => !($r['mask'] === '0' || ($all && $r['address'] === $REMOTE_V6))));
  config_set_path("installedpackages/wireguard/peers/item/{$i}/allowedips/row", $rows);
}
if ($all) {
  config_del_path('unbound/python'); config_del_path('unbound/python_script');
  config_set_path('aliases/alias', array_values(array_filter(config_get_path('aliases/alias', []),
    fn($a) => !in_array($a['name'], ['NETFLIX_V4', 'NETFLIX_V6']))));
  config_set_path('gateways/gateway_item', array_values(array_filter(config_get_path('gateways/gateway_item', []),
    fn($g) => $g['name'] !== $GW_V6)));
  config_set_path('nat/outbound/rule', array_values(array_filter(config_get_path('nat/outbound/rule', []), fn($r) => !$tagged($r))));
  config_del_path("interfaces/{$WG_IF}/ipaddrv6"); config_del_path("interfaces/{$WG_IF}/subnetv6"); config_del_path("interfaces/{$WG_IF}/mss");
}
write_config("nflx rollback ({$mode})");
wg_tunnel_sync([$WG_TUN], false, true);
if ($all) {
  mwexec('/usr/local/etc/rc.d/nflx_pfd.sh stop; rm -f /usr/local/etc/rc.d/nflx_pfd.sh');
  services_unbound_configure();
  mwexec("/sbin/ifconfig {$WG_TUN} inet6 {$LOCAL_V6} delete");
  system_routing_configure();
}
setup_gateways_monitor();
filter_configure_sync();
echo "rolled back ({$mode})\n";
