<?php
/*
 * Site A (OPNsense, the "exit" side): accept Site B's policy-routed traffic and NAT it out WAN A.
 * Everything here can also be done in the GUI (see README); this is the scripted version.
 *
 *   cp /conf/config.xml /conf/config.xml.bak-nflx
 *   php exit-side.php
 *   configctl template reload OPNsense/Wireguard
 *   wg syncconf wg0 /usr/local/etc/wireguard/wg0.conf     # applies peers without dropping the tunnel
 *   configctl filter reload
 *
 * Tested on OPNsense 26.7. Edit the values below. Find UUIDs with:
 *   grep -B2 -A8 '<server uuid\|<client uuid' /conf/config.xml
 */
require_once 'config.inc';
require_once 'util.inc';
use OPNsense\Core\Config;

// ---- edit me ----------------------------------------------------------------
$INSTANCE_UUID = '00000000-0000-0000-0000-000000000000';   // VPN > WireGuard > Instances: this site's instance
$PEER_UUID     = '00000000-0000-0000-0000-000000000000';   // VPN > WireGuard > Peers: Site B
$WG_IF         = 'opt6';            // assigned interface of the WG instance
$SITE_B_LAN4   = '192.168.1.0/24';  // Site B's LAN (already routed here by the existing S2S)
$LOCAL_V6      = 'fd00:99::2';      // Site A tunnel ULA
$REMOTE_V6     = 'fd00:99::1';      // Site B tunnel ULA
$TUNNEL_V6     = 'fd00:99::/64';
// -----------------------------------------------------------------------------

$srv = new OPNsense\Wireguard\Server();
$cli = new OPNsense\Wireguard\Client();
$fil = new OPNsense\Firewall\Filter();
$s = $srv->getNodeByReference("servers.server.{$INSTANCE_UUID}");
$c = $cli->getNodeByReference("clients.client.{$PEER_UUID}");
if ($s === null || $c === null) { fwrite(STDERR, "instance or peer UUID not found\n"); exit(1); }

// IPv6 on the tunnel; the peer is allowed to send from its tunnel v6 address
if (strpos((string)$s->tunneladdress, $LOCAL_V6) === false) { $s->tunneladdress = $s->tunneladdress . ",{$LOCAL_V6}/64"; }
if (strpos((string)$c->tunneladdress, $REMOTE_V6) === false) { $c->tunneladdress = $c->tunneladdress . ",{$REMOTE_V6}/128"; }

$have = [];
foreach ($fil->rules->rule->iterateItems() as $r) { $have[] = (string)$r->description; }
foreach ($fil->snatrules->rule->iterateItems() as $r) { $have[] = (string)$r->description; }

// The automatic "WireGuard" group rule is IPv4-only in many setups; add an explicit v6 pass.
if (!in_array('[nflx] Site B tunnel IPv6 in', $have)) {
  $r = $fil->rules->rule->Add();
  $r->setNodes(['enabled' => '1', 'sequence' => '212', 'action' => 'pass', 'quick' => '1', 'interface' => $WG_IF,
    'direction' => 'in', 'ipprotocol' => 'inet6', 'protocol' => 'any', 'source_net' => $TUNNEL_V6,
    'destination_net' => 'any', 'description' => '[nflx] Site B tunnel IPv6 in']);
}
// Outbound NAT: Site B's LAN v4 and the tunnel v6 leave as WAN A's address
if (!in_array('[nflx] Site B LAN v4 to WAN', $have)) {
  $r = $fil->snatrules->rule->Add();
  $r->setNodes(['enabled' => '1', 'sequence' => '110', 'interface' => 'wan', 'ipprotocol' => 'inet', 'protocol' => 'any',
    'source_net' => $SITE_B_LAN4, 'destination_net' => 'any', 'target' => 'wanip', 'description' => '[nflx] Site B LAN v4 to WAN']);
}
if (!in_array('[nflx] Site B tunnel v6 NAT66 to WAN', $have)) {
  $r = $fil->snatrules->rule->Add();
  $r->setNodes(['enabled' => '1', 'sequence' => '111', 'interface' => 'wan', 'ipprotocol' => 'inet6', 'protocol' => 'any',
    'source_net' => $TUNNEL_V6, 'destination_net' => 'any', 'target' => 'wanip', 'description' => '[nflx] Site B tunnel v6 NAT66 to WAN']);
}

foreach ([$srv, $cli, $fil] as $m) {
  $v = $m->performValidation();
  if (count($v)) { foreach ($v as $e) fwrite(STDERR, $e->getField() . ': ' . $e->getMessage() . "\n"); exit(2); }
}
foreach ([$srv, $cli, $fil] as $m) { $m->serializeToConfig(); }
Config::getInstance()->save();
echo "saved; now reload WireGuard + filter (see header)\n";
