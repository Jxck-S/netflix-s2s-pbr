#!/bin/sh
# Boot/start script for nflx-pfd (pfSense runs /usr/local/etc/rc.d/*.sh at boot)
PID=/var/run/nflx-pfd.pid
case "$1" in
  start)
    cp /usr/local/share/nflx/nflxhook.py /var/unbound/nflxhook.py
    [ -f $PID ] && kill -0 "$(cat $PID)" 2>/dev/null && exit 0
    /usr/sbin/daemon -r -P $PID -f /usr/local/sbin/nflx-pfd.py ;;
  stop)
    [ -f $PID ] && kill "$(cat $PID)" ; rm -f $PID ;;
  restart) $0 stop; sleep 1; $0 start ;;
esac
