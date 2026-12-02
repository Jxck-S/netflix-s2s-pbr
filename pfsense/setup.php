<?php
/*
 * Site B (pfSense, the "policy" side) setup, in stages.
 *
 *   php -f setup.php tunnel6   # IPv6 + MSS on the WG interface, peer allowed IP, v6 gateway, NAT66
 *   php -f setup.php aliases   # NETFLIX_V4 / NETFLIX_V6 urltable aliases (files kept fresh by nflx-pfd)
 *   php -f setup.php unbound   # enable the Unbound python module (nflxhook)
 *   php -f setup.php rules     # peer 0.0.0.0/0 + ::/0, PBR rules at the top of LAN
 *
 * Run each stage, then verify (see README) before the next. Back up first:
 *   cp /cf/conf/config.xml /cf/conf/config.xml.bak-nflx
 *
 * Tested on pfSense CE 2.8.1 with the WireGuard package. Edit the values below.
 */
require_once("config.inc"); require_once("functions.inc"); require_once("interfaces.inc");
require_once("gwlb.inc"); require_once("filter.inc"); require_once("services.inc"); require_once("unbound.inc");
require_once("/usr/local/pkg/wireguard/includes/wg.inc");

// ---- edit me ----------------------------------------------------------------
$WG_IF       = 'opt8';            // pfSense interface name of the assigned WG tunnel (Interfaces > Assignments)
$WG_TUN      = 'tun_wg1';         // its device name
$LAN_IF      = 'lan';             // interface whose clients get policy-routed
$PEER_PUBKEY = 'SITE_A_PUBLIC_KEY_BASE64=';   // Site A's WireGuard public key (identifies the peer)
$LOCAL_V6    = 'fd00:99::1';      // Site B tunnel ULA (/64)
$REMOTE_V6   = 'fd00:99::2';      // Site A tunnel ULA
$GW_V4       = 'SITE_A';          // EXISTING IPv4 gateway pointing at Site A's tunnel address
$GW_V6       = 'SITE_A_V6';       // IPv6 gateway this script creates
// -----------------------------------------------------------------------------

function peer_rows_update(callable $fn) {
  global $PEER_PUBKEY;
  foreach (config_get_path('installedpackages/wireguard/peers/item', []) as $i => $p) {
    if ($p['publickey'] !== $PEER_PUBKEY) continue;
    $rows = $fn($p['allowedips']['row'] ?? []);
    config_set_path("installedpackages/wireguard/peers/item/{$i}/allowedips/row", $rows);
    return true;
  }
  fwrite(STDERR, "peer with that public key not found\n"); exit(1);
}

$stage = $argv[1] ?? '';
switch ($stage) {
case 'tunnel6':
  config_set_path("interfaces/{$WG_IF}/ipaddrv6", $LOCAL_V6);
  config_set_path("interfaces/{$WG_IF}/subnetv6", '64');
  config_set_path("interfaces/{$WG_IF}/mss", '1420');   // pfSense clamps to this minus 40 (v4) / 60 (v6)
  peer_rows_update(function ($rows) use ($REMOTE_V6) {
    if (!in_array($REMOTE_V6, array_column($rows, 'address')))
      $rows[] = ['address' => $REMOTE_V6, 'mask' => '128', 'descr' => 'Site A tunnel v6'];
    return $rows;
  });
  $gws = config_get_path('gateways/gateway_item', []);
  if (!in_array($GW_V6, array_column($gws, 'name'))) {
    $gws[] = ['interface' => $WG_IF, 'gateway' => $REMOTE_V6, 'name' => $GW_V6, 'weight' => '1',
              'ipprotocol' => 'inet6', 'descr' => 'Site A IPv6 via WireGuard', 'monitor' => $REMOTE_V6];
    config_set_path('gateways/gateway_item', $gws);
  }
  // NAT66: LAN's global v6 -> our tunnel ULA, because Site A has no route back to our prefix
  $rules = config_get_path('nat/outbound/rule', []);
  if (!in_array('[nflx] LAN v6 NAT66 into tunnel', array_column($rules, 'descr'))) {
    $rules[] = ['source' => ['network' => $LAN_IF], 'sourceport' => '', 'descr' => '[nflx] LAN v6 NAT66 into tunnel',
                'target' => '', 'interface' => $WG_IF, 'poolopts' => '', 'source_hash_key' => '', 'ipprotocol' => 'inet6',
                'destination' => ['any' => ''], 'created' => make_config_revision_entry(), 'updated' => make_config_revision_entry()];
    config_set_path('nat/outbound/rule', $rules);
  }
  write_config('nflx: tunnel IPv6 + v6 gateway + NAT66');
  interface_configure($WG_IF, true);
  wg_tunnel_sync([$WG_TUN], false, true);
  setup_gateways_monitor();   // see README gotcha: a WG sync can leave tunnel gateways unmonitored
  system_routing_configure();
  filter_configure_sync();
  break;

case 'aliases':
  $al = config_get_path('aliases/alias', []);
  foreach (['NETFLIX_V4' => 'IPv4', 'NETFLIX_V6' => 'IPv6'] as $n => $fam) {
    if (in_array($n, array_column($al, 'name'))) continue;
    // urltable alias = pfSense reloads the table from /var/db/aliastables/<name>.txt on every filter reload.
    // nflx-pfd keeps that file fresh, so the URL is never actually fetched.
    $al[] = ['name' => $n, 'type' => 'urltable', 'url' => "https://127.0.0.1/{$n}.placeholder", 'updatefreq' => '30',
             'address' => '', 'descr' => "Netflix {$fam} IPs learned from DNS (nflx-pfd)", 'detail' => ''];
  }
  config_set_path('aliases/alias', $al);
  write_config('nflx: NETFLIX_V4/V6 aliases');
  filter_configure_sync();
  break;

case 'unbound':
  config_set_path('unbound/python', '');
  config_set_path('unbound/python_order', 'pre_validator');
  config_set_path('unbound/python_script', 'nflxhook');
  write_config('nflx: Unbound python module nflxhook');
  services_unbound_configure();
  break;

case 'unbound-off':
  config_del_path('unbound/python');
  config_del_path('unbound/python_script');
  write_config('nflx: Unbound python module disabled');
  services_unbound_configure();
  break;

case 'rules':
  // WireGuard drops packets whose destination isn't in the peer's AllowedIPs, so the peer must allow
  // everything. pfSense's WG package does NOT install routes for AllowedIPs, so the default route is unchanged.
  peer_rows_update(function ($rows) {
    $have = array_map(fn($r) => $r['address'] . '/' . $r['mask'], $rows);
    if (!in_array('0.0.0.0/0', $have)) $rows[] = ['address' => '0.0.0.0', 'mask' => '0', 'descr' => 'nflx PBR (no route; pf route-to only)'];
    if (!in_array('::/0', $have))      $rows[] = ['address' => '::',      'mask' => '0', 'descr' => 'nflx PBR v6 (no route; pf route-to only)'];
    return $rows;
  });
  $rules = config_get_path('filter/rule', []);
  $descrs = array_column($rules, 'descr');
  $new = [];
  foreach ([['inet', 'NETFLIX_V4', $GW_V4], ['inet6', 'NETFLIX_V6', $GW_V6]] as [$proto, $alias, $gw]) {
    $d = "[nflx] LAN {$proto} Netflix domains via {$gw}";
    if (in_array($d, $descrs)) continue;
    $new[] = ['id' => '', 'tracker' => (string)(time() . count($new)), 'type' => 'pass', 'interface' => $LAN_IF,
              'ipprotocol' => $proto, 'tag' => '', 'tagged' => '', 'max' => '', 'max-src-nodes' => '', 'max-src-conn' => '',
              'max-src-states' => '', 'statetimeout' => '', 'statetype' => 'keep state', 'os' => '',
              'source' => ['network' => $LAN_IF], 'destination' => ['address' => $alias], 'descr' => $d, 'gateway' => $gw,
              'created' => make_config_revision_entry(), 'updated' => make_config_revision_entry()];
  }
  $pos = 0;   // insert above the first LAN rule so these match first
  foreach ($rules as $k => $r) { if (($r['interface'] ?? '') === $LAN_IF) { $pos = $k; break; } }
  array_splice($rules, $pos, 0, $new);
  config_set_path('filter/rule', $rules);
  write_config('nflx: peer 0/0 + ::/0, LAN PBR rules');
  wg_tunnel_sync([$WG_TUN], false, true);
  setup_gateways_monitor();
  filter_configure_sync();
  break;

default:
  fwrite(STDERR, "usage: php -f setup.php tunnel6|aliases|unbound|unbound-off|rules\n"); exit(64);
}
echo "{$stage}: done\n";
