# Unbound python module: report A/AAAA answers for target domains to nflx-pfd.
# Read-only: never modifies qstate.return_msg, so answers and DNSSEC are untouched.
import socket

SUFFIXES = ('netflix.com', 'netflix.net', 'nflxext.com', 'nflxso.net', 'nflximg.com', 'nflximg.net')
DEST = ('127.0.0.1', 5359)
_sock = None


def _match(name):
    n = name.lower().rstrip('.')
    return any(n == s or n.endswith('.' + s) for s in SUFFIXES)


def init_standard(id, env):
    global _sock
    _sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    _sock.setblocking(False)
    return True


def init(id, cfg):
    return init_standard(id, None)


def deinit(id):
    return True


def inform_super(id, qstate, superqstate, qdata):
    return True


def _report(qstate):
    msg = qstate.return_msg
    if msg is None or msg.rep is None:
        return
    rep = msg.rep
    if rep.security == sec_status_bogus:
        return
    hit = _match(qstate.qinfo.qname_str)
    rrsets = [rep.rrsets[i] for i in range(rep.an_numrrsets)]
    if not hit:
        hit = any(_match(rr.rk.dname_str) for rr in rrsets)
    if not hit:
        return
    for rr in rrsets:
        t = rr.rk.type_str  # rk.type is network byte order; use the string form
        if t == 'A':
            fam, ln, tag = socket.AF_INET, 4, 'A'
        elif t == 'AAAA':
            fam, ln, tag = socket.AF_INET6, 16, 'AAAA'
        else:
            continue
        d = rr.entry.data
        for j in range(d.count):
            raw = d.rr_data[j]
            if isinstance(raw, str):
                raw = raw.encode('latin-1')
            if len(raw) != ln + 2:
                continue
            ip = socket.inet_ntop(fam, bytes(raw[2:2 + ln]))
            line = '%s %s %s\n' % (tag, ip, rr.rk.dname_str.rstrip('.'))
            try:
                _sock.sendto(line.encode(), DEST)
            except OSError:
                pass


def operate(id, event, qstate, qdata):
    if event in (MODULE_EVENT_NEW, MODULE_EVENT_PASS):
        qstate.ext_state[id] = MODULE_WAIT_MODULE
        return True
    if event == MODULE_EVENT_MODDONE:
        try:
            _report(qstate)
        except Exception as e:
            log_err('nflxhook: %r' % e)
        qstate.ext_state[id] = MODULE_FINISHED
        return True
    qstate.ext_state[id] = MODULE_ERROR
    return True
