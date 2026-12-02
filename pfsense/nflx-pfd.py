#!/usr/local/bin/python3.11 -I
"""Receive IPs from the Unbound nflxhook module and keep pf tables NETFLIX_V4/V6 in sync."""
import ipaddress, os, socket, subprocess, syslog, time

SUFFIXES = ('netflix.com', 'netflix.net', 'nflxext.com', 'nflxso.net', 'nflximg.com', 'nflximg.net')
TABLES = {4: 'NETFLIX_V4', 6: 'NETFLIX_V6'}
DIR = '/var/db/aliastables'
STATE = '/var/db/nflx-pfd.state'
EXPIRE = 3 * 86400
SYNC_EVERY = 60

seen = {}  # ip -> last seen epoch


def log(m):
    syslog.syslog(syslog.LOG_NOTICE, m)


def ok_name(n):
    n = n.lower().rstrip('.')
    return any(n == s or n.endswith('.' + s) for s in SUFFIXES)


def ok_ip(s):
    try:
        ip = ipaddress.ip_address(s)
    except ValueError:
        return None
    if not ip.is_global or ip.is_multicast:
        return None
    return ip


def pfctl(table, *args):
    subprocess.run(['/sbin/pfctl', '-q', '-t', table, '-T', *args],
                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def write_files():
    for v, t in TABLES.items():
        ips = sorted(i for i in seen if ipaddress.ip_address(i).version == v)
        p = os.path.join(DIR, t + '.txt')
        tmp = p + '.nflx'
        with open(tmp, 'w') as f:
            f.write('# managed by nflx-pfd\n')
            f.writelines(i + '\n' for i in ips)
        os.replace(tmp, p)
    with open(STATE + '.tmp', 'w') as f:
        f.writelines('%s %d\n' % kv for kv in seen.items())
    os.replace(STATE + '.tmp', STATE)


def load():
    try:
        with open(STATE) as f:
            for line in f:
                ip, ts = line.split()
                if ok_ip(ip):
                    seen[ip] = int(ts)
    except (OSError, ValueError):
        pass


def sync():
    now = time.time()
    dead = [i for i, ts in seen.items() if now - ts > EXPIRE]
    for i in dead:
        del seen[i]
        pfctl(TABLES[ipaddress.ip_address(i).version], 'delete', i)
    write_files()
    for v, t in TABLES.items():
        pfctl(t, 'add', '-f', os.path.join(DIR, t + '.txt'))
    if dead:
        log('expired %d entries' % len(dead))


def main():
    os.makedirs(DIR, exist_ok=True)
    load()
    sync()
    s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    s.bind(('127.0.0.1', 5359))
    s.settimeout(5)
    log('started with %d entries' % len(seen))
    last_sync, dirty = time.time(), False
    while True:
        try:
            data, _ = s.recvfrom(512)
            parts = data.decode('ascii', 'replace').split()
            if len(parts) == 3 and parts[0] in ('A', 'AAAA') and ok_name(parts[2]):
                ip = ok_ip(parts[1])
                if ip:
                    k = str(ip)
                    if k not in seen:
                        pfctl(TABLES[ip.version], 'add', k)
                        log('add %s (%s)' % (k, parts[2]))
                        dirty = True
                    seen[k] = int(time.time())
        except socket.timeout:
            pass
        if dirty or time.time() - last_sync > SYNC_EVERY:
            if time.time() - last_sync > SYNC_EVERY:
                sync()
            else:
                write_files()
            last_sync, dirty = time.time(), False


if __name__ == '__main__':
    syslog.openlog('nflx-pfd')
    main()
