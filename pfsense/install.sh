#!/bin/sh
# Install the DNS -> pf table pieces on Site B (pfSense). Run as root from this directory:
#   sh install.sh
# Then: php -f setup.php aliases && php -f setup.php unbound   (this script does both, with a DNS self-test)
set -e
cd "$(dirname "$0")"

install -d -m 755 /usr/local/share/nflx
install -m 644 nflxhook.py   /usr/local/share/nflx/nflxhook.py
install -m 644 setup.php rollback.php /usr/local/share/nflx/
install -m 755 nflx-pfd.py   /usr/local/sbin/nflx-pfd.py
install -m 755 nflx_pfd.sh   /usr/local/etc/rc.d/nflx_pfd.sh   # pfSense runs rc.d/*.sh at boot

mkdir -p /var/db/aliastables
for t in NETFLIX_V4 NETFLIX_V6; do
  [ -s /var/db/aliastables/$t.txt ] || echo '# managed by nflx-pfd' > /var/db/aliastables/$t.txt
done

/usr/local/bin/python3.11 -m py_compile /usr/local/share/nflx/nflxhook.py
/usr/local/etc/rc.d/nflx_pfd.sh start
sleep 1
pgrep -f nflx-pfd.py >/dev/null && echo "nflx-pfd running"

php -f setup.php aliases

set +e
php -f setup.php unbound
sleep 3
if drill -Q www.netflix.com @127.0.0.1 A >/dev/null 2>&1 && drill -Q example.com @127.0.0.1 A | grep -q .; then
  echo "unbound resolving OK with nflxhook"
else
  echo "unbound FAILED with the module -> disabling it"
  php -f setup.php unbound-off
fi
