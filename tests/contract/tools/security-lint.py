#!/usr/bin/env python3
"""Security lint: static gates for the vulnerability classes reported against
WP Project Manager Free and Pro, so the same kind of bug cannot come back
unnoticed.

    python3 tests/contract/tools/security-lint.py <free-dir> [<pro-dir>]

Prints `path:line: [CLASS] message` for every finding that is not in
security-lint-baseline.json and exits 1 when there is one. Each rule is a
heuristic: it reads one function at a time and follows local assignments a
few levels. An entry in the baseline needs a one-line reason and must be a
real false positive (the code was read).
"""

import bisect
import json
import os
import re
import sys

FILES = []  # PHP files of the root being scanned, for caller lookups.
HERE = os.path.dirname(os.path.abspath(__file__))
BASELINE = os.path.join(HERE, 'security-lint-baseline.json')
ROUTE_LINT = os.path.join(HERE, 'route-lint.php')

SKIP_DIRS = {'vendor', 'node_modules', 'dist', 'build', 'tests', '.git', 'appsero-zips', 'stripe-php', '.playwright-mcp', 'languages'}
SKIP_TOP = {'plugins', 'Lib'}  # Pro: the local Free/mail-log copies (git-ignored) and the vendored Appsero client.

MSG = {
    'ROUTE_NO_PERMISSION': 'broken access control: register_rest_route() without permission_callback. Use $this->route() with a permission class, or a *_permissions_check on a core/Caps.php capability.',
    'ROUTE_PUBLIC_CALLBACK': 'broken access control: permission_callback is always true. Use a permission class on a pm_* capability.',
    'ROUTE_PUBLIC_ACCESS': 'broken access control: Public_Access on a route that is not on the route-lint.php allow-list (webhooks, OAuth). Use a real permission class.',
    'SQLI': 'SQL injection: a variable reaches the query without $wpdb->prepare(). Use placeholders; table names from esc_sql( $wpdb->prefix . "pm_x" ); id lists through array_map( "absint" ).',
    'SQLI_RAW': 'SQL injection: a variable in an Eloquent *Raw()/DB::raw() fragment. Bind it ("?" + bindings) or move the query to a store with $wpdb->prepare().',
    'OBJECT_INJECTION': 'PHP object injection: unserialize()/maybe_unserialize() of stored or request data. Use wedevs_pm_safe_unserialize() / wedevs_pm_pro_safe_unserialize().',
    'DYNAMIC_CALL': 'code execution: a function, method or class name comes from request input. Map the input to a fixed allow-list of callables.',
    'SECRET_EXPOSURE': 'information exposure: user_pass / user_activation_key read for output. Return the PM user shape (User_Response::item()).',
    'USER_OBJECT_EXPOSURE': 'information exposure: a raw WP_User (password hash, caps) goes into a response. Return User_Response::item() / ::prepare() instead.',
    'SSL_VERIFY_OFF': 'SSRF / spoofed remote data: sslverify => false. Keep TLS verification on.',
    'OPTION_UPDATE': 'arbitrary option update: the option name comes from request input. Use a fixed option name or an allow-list.',
    'FILE_PATH': 'path traversal / file exposure: a filesystem path comes from request input. Use attachment ids and wp_unique_filename() under a fixed dir.',
    'FILE_STORE': 'file exposure: a PM upload outside the protected pm-files store. Upload through WeDevs\\PM\\Core\\File_System\\File_System::upload( $file, $error, true ).',
    'XSS_REACT': 'XSS: dangerouslySetInnerHTML / innerHTML without sanitizeHtml() / renderRichText() (DOMPurify). Pipe the HTML through @lib/sanitize.',
    'XSS_PHP_VIEW': 'XSS: a variable echoed in a template without esc_html / esc_attr / esc_url / wp_kses_post.',
    'CSRF_HANDLER': 'CSRF / missing authorization: wp_ajax_ / admin_post_ handler without a nonce check (check_ajax_referer / wp_verify_nonce) and a capability check.',
    'CI_SCRIPT_INJECTION': 'CI script injection: a workflow input or event field is interpolated into run:. Pass it through env: and quote "$VAR".',
    'CSV_INJECTION': 'CSV formula injection: fputcsv() with user text. Use the guarded wrapper (wedevs_pm_pro_fputcsv) that prefixes = + - @ cells.',
}

TAINT = re.compile(r'\$_(GET|POST|REQUEST|COOKIE|FILES|SERVER)\b|\$request\b|->get_(param|params|json_params|body_params|query_params|file_params|url_params)\s*\(|\bfile_get_contents\s*\(\s*.php://input')
# Calls whose result is no longer attacker-shaped (ids, stored rows, fixed lookups).
TAINT_SAFE = r'absint|intval|floatval|boolval|count|sanitize_key|sanitize_file_name|sanitize_title|basename|wp_basename|get_attached_file|get_post|get_userdata|in_array|is_numeric|isset|empty|array_key_exists|wp_verify_nonce|hash_equals|->url_param|->id_param|->in_project|->read|->find|->find_first'
# String literals the rules need to see in ns (callback names and $_FILES keys).
KEEP_LITERALS = {'tmp_name', 'absint', 'intval'}
SANITIZERS_JS = re.compile(r'sanitizeHtml|renderRichText|DOMPurify|purify\.sanitize')
VAR = re.compile(r'self::\$\w+|static::\$\w+|\$this->\w+\b(?!\s*\()|\$\w+')
# esc_sql() is no guard outside quotes (ORDER BY, IN lists), so its argument is checked like any other value.
SQL_SAFE_CALLS = r'wedevs_pm_get_prepare_format|absint|intval|floatval|count|wedevs_pm_tb_prefix|wedevs_pm_pro_tb_prefix|get_current_user_id|wp_parse_id_list|array_fill|sanitize_key|\$wpdb->prepare|\$wpdb->esc_like|array_map(?=\s*\(\s*[\'"](?:absint|intval)[\'"])|(?:\$this->|self::|static::)(?:sanitize|validate|esc)_\w+'
ESC_CALLS = r'sanitize_hex_color|esc_html|esc_attr|esc_url|esc_textarea|esc_js|esc_html__|esc_attr__|esc_html_x|esc_attr_x|wp_kses|wp_kses_post|wp_kses_data|wedevs_pm_pro_pdf_kses|absint|intval|number_format_i18n|number_format|wp_json_encode|json_encode|count|sanitize_text_field|selected|checked|disabled'


# ------------------------------------------------------------------ source

def mask(src):
    """Return (cc, ns), both the length of src. cc: comments and inline HTML
    blanked. ns: cc with string bodies blanked too, except $var interpolation
    in double-quoted strings and heredocs."""
    n = len(src)
    cc, ns = list(src), list(src)

    def blank(lst, a, b):
        for k in range(a, min(b, n)):
            if lst[k] != '\n':
                lst[k] = ' '

    def interp(a, b):
        keep = set()
        for m in re.finditer(r'\{\$[^}]*\}|\$\w+(?:->\w+|\[[^\]]*\])*', src[a:b]):
            keep.update(range(a + m.start(), a + m.end()))
        for k in range(a, b):
            if k not in keep and ns[k] != '\n':
                ns[k] = ' '

    i, php = 0, False
    while i < n:
        if not php:
            j = src.find('<?', i)
            j = n if j < 0 else j
            blank(cc, i, j)
            blank(ns, i, j)
            if j >= n:
                break
            i = j + (5 if src.startswith('<?php', j) else 3 if src.startswith('<?=', j) else 2)
            php = True
            continue
        c = src[i]
        if src.startswith('?>', i):
            php = False
            i += 2
        elif src.startswith('//', i) or (c == '#' and not src.startswith('#[', i)):
            j = i
            while j < n and src[j] != '\n' and not src.startswith('?>', j):
                j += 1
            blank(cc, i, j)
            blank(ns, i, j)
            i = j
        elif src.startswith('/*', i):
            j = src.find('*/', i + 2)
            j = n if j < 0 else j + 2
            blank(cc, i, j)
            blank(ns, i, j)
            i = j
        elif c in '\'"':
            j = i + 1
            while j < n and src[j] != c:
                j += 2 if src[j] == '\\' else 1
            if src[i + 1:j] not in KEEP_LITERALS:
                (blank(ns, i + 1, j) if c == "'" else interp(i + 1, j))
            i = j + 1
        elif src.startswith('<<<', i):
            m = re.match(r'<<<[ \t]*([\'"]?)(\w+)\1\r?\n', src[i:])
            end = re.compile(r'^[ \t]*' + m.group(2) + r'\b', re.M).search(src, i + m.end()) if m else None
            if not end:
                i += 3
                continue
            (blank(ns, i + m.end(), end.start()) if m.group(1) == "'" else interp(i + m.end(), end.start()))
            i = end.end()
        else:
            i += 1
    return ''.join(cc), ''.join(ns)


def close_of(text, i, pair='()'):
    """Index of the bracket that closes text[i] (an opening bracket)."""
    depth = 0
    for k in range(i, len(text)):
        if text[k] == pair[0]:
            depth += 1
        elif text[k] == pair[1]:
            depth -= 1
            if depth == 0:
                return k
    return len(text) - 1


def split_args(text):
    out, depth, start = [], 0, 0
    for k, ch in enumerate(text):
        if ch in '([{':
            depth += 1
        elif ch in ')]}':
            depth -= 1
        elif ch == ',' and depth == 0:
            out.append((start, k))
            start = k + 1
    out.append((start, len(text)))
    return [(a, b) for a, b in out if text[a:b].strip()]


class Php:
    def __init__(self, path, rel, src):
        self.path, self.rel, self.src = path, rel, src
        self.cc, self.ns = mask(src)
        self.nl = [m.start() for m in re.finditer('\n', src)]
        self._fns = None

    def line(self, idx):
        return bisect.bisect_left(self.nl, idx) + 1

    def call_args(self, open_idx):
        """[(start, end)] spans of the arguments of the call whose '(' is at open_idx."""
        close = close_of(self.ns, open_idx)
        return [(open_idx + 1 + a, open_idx + 1 + b) for a, b in split_args(self.ns[open_idx + 1:close])], close

    def functions(self):
        """[(start, body_open, body_close, name, signature)] of every function and closure."""
        if self._fns is None:
            self._fns = []
            for m in re.finditer(r'\bfunction\b\s*&?\s*(\w*)\s*\(', self.ns):
                pc = close_of(self.ns, m.end() - 1)
                body = re.match(r'\s*(?:use\s*\([^)]*\)\s*)?(?::\s*\??[\w\\]+\s*)?\{', self.ns[pc + 1:])
                if body:
                    brace = pc + body.end()
                    self._fns.append((m.start(), brace, close_of(self.ns, brace, '{}'), m.group(1), self.ns[m.start():brace]))
        return self._fns

    def enclosing(self, idx, named=False):
        best = None
        for fn in self.functions():
            if fn[0] <= idx <= fn[2] and (fn[3] or not named):
                best = fn
        return best

    def func_start(self, idx):
        fn = self.enclosing(idx)
        return fn[0] if fn else 0

    def func_body(self, idx):
        fn = self.enclosing(idx)
        return (fn[0], fn[2]) if fn else (0, len(self.ns))

    def func_name(self, idx):
        fn = self.enclosing(idx, named=True)
        return fn[3] if fn else ''

    def assignments(self, name, idx, with_pos=False):
        """Right-hand sides assigned to name ($x, $this->x, self::$x) before idx; with_pos
        gives (rhs, offset) so each one can be read in its own function."""
        prop = name.startswith('$this->') or '::' in name
        if prop:
            short = name.split('->')[-1].split('::')[-1].lstrip('$')
            lo, hi = 0, len(self.ns)
            pat = r'(?:\$this->|self::\$|static::\$|(?:private|protected|public|var)\s+(?:static\s+)?\$)' + short + r'\b'
        else:
            lo, hi = self.func_start(idx), idx
            pat = r'(?<![\w$>:])' + re.escape(name) + r'\b'
        rhs = []
        fn = self.enclosing(idx)
        for m in re.finditer(pat + r'(?:\s*\[[^\]]*\])*\s*(\.|\?\?)?=(?![=>])', self.ns[lo:hi]):
            a = b = lo + m.end()
            depth = 0
            while b < len(self.ns) and not (self.ns[b] == ';' and depth == 0):
                depth += self.ns[b] in '([{'
                depth -= self.ns[b] in ')]}'
                b += 1
            # A plain `$x = ...` at the top level of the function, not reading $x, overrides what came before.
            body = self.ns[fn[1]:lo + m.start()] if fn and not prop else ''
            if (body and not m.group(1) and '[' not in m.group(0) and body.count('{') - body.count('}') == 1
                    and not re.search(re.escape(name) + r'\b', strip_calls(self.ns[a:b], SQL_SAFE_CALLS))):
                rhs = []
            rhs.append((self.ns[a:b], a))
        for m in re.finditer(r'(?:\blist\s*\(|\[)([^;=]*?)[)\]]\s*=(?![=>])([^;]*);', self.ns[lo:hi]):
            if re.search(re.escape(name) + r'\b', m.group(1)):
                rhs.append((m.group(2), lo + m.start(2)))
        for m in re.finditer(r'foreach\s*\(', self.ns[lo:hi]):
            o = lo + m.end() - 1
            inner = self.ns[o + 1:close_of(self.ns, o)]
            parts = re.split(r'\bas\b', inner, maxsplit=1)
            if len(parts) == 2 and re.search(re.escape(name) + r'\b', parts[1]):
                rhs.append((parts[0], o + 1))
        return rhs if with_pos else [r for r, _ in rhs]

    def var_refs(self, expr):
        refs = []
        for m in VAR.finditer(expr):
            v = m.group(0)
            if v in ('$wpdb', '$this') or v.startswith('$wpdb->'):
                continue
            refs.append(v)
        return refs


def strip_calls(expr, names):
    """Remove calls to the given functions (and their arguments) from expr."""
    pat = re.compile(r'(?:' + names + r')\s*\(')
    while True:
        m = pat.search(expr)
        if not m:
            return expr
        close = close_of(expr, m.end() - 1)
        expr = expr[:m.start()] + ' 0 ' + expr[close + 1:]


def strip_casts(expr):
    """Drop `(int) <operand>` (and float/bool casts) with the whole operand chain."""
    while True:
        m = re.search(r'\(\s*(?:int|integer|float|double|bool|boolean)\s*\)\s*', expr)
        if not m:
            return expr
        k = m.end()
        op = re.match(r'\$\w+|[\w\\]+(?=\s*[(:])|\(', expr[k:])
        if op:
            k += 0 if op.group(0) == '(' else op.end()
            while True:
                nxt = re.match(r'\s*(?:->|::)\$?\w+|\s*(?=[(\[])', expr[k:])
                if not nxt or k >= len(expr):
                    break
                k += nxt.end()
                if k < len(expr) and expr[k] in '([':
                    k = close_of(expr, k, '()' if expr[k] == '(' else '[]') + 1
                elif not nxt.group(0).strip():
                    break
        expr = expr[:m.start()] + ' 0 ' + expr[k:]


def safe_closure_calls(f, expr, idx, depth, seen, safe):
    """`$money( $x )` where $money = function () { return number_format(...); } is safe whatever $x is."""
    for vm in reversed(list(re.finditer(r'(?<![\w$>:])(\$\w+)\s*\(', expr))):
        defs = list(re.finditer(re.escape(vm.group(1)) + r'\s*=\s*(?:static\s+)?function\b', f.ns[:idx]))
        fn = defs and next((x for x in f.functions() if x[0] == defs[-1].end() - 8), None)
        if not fn or depth > 6:
            continue
        rets = list(re.finditer(r'\breturn\b([^;]*);', f.ns[fn[1]:fn[2]]))
        if rets and not any(sql_unsafe(f, r.group(1), fn[1] + r.start(), depth + 1, seen, safe) for r in rets):
            o = vm.end() - 1
            expr = expr[:vm.start()] + ' 0 ' + expr[close_of(expr, o) + 1:]
    return expr


def allow_listed(expr):
    """`in_array( $x, [...], true ) ? $x : 'd'` keeps only allow-listed values; any other
    ternary reaches SQL only through its branches."""
    for q in [k for k, ch in enumerate(expr) if ch == '?' and expr[k + 1:k + 2] not in ('?', '-', '>', ':') and expr[k - 1:k] != '?'][::-1]:
        depth, a = 0, q
        while a > 0:
            ch = expr[a - 1]
            depth += ch in ')]}'
            depth -= ch in '([{'
            if depth < 0 or (depth == 0 and ch in ',='):
                break
            a -= 1
        cond = expr[a:q]
        tail = expr[q + 1:]
        guard = re.search(r'in_array\s*\(\s*(\$[\w\[\]\'"\->]+)', cond)
        if guard:
            tail = tail.replace(guard.group(1), ' 0 ')
        expr = expr[:a] + ' ' * len(cond) + ' ' + tail
    return expr


def closures_to_returns(expr):
    """Replace each closure in expr with what it returns (array_map( function... ) id lists)."""
    while True:
        m = re.search(r'\bfunction\s*\([^)]*\)\s*(?:use\s*\([^)]*\)\s*)?(?::\s*\??[\w\\]+\s*)?\{', expr)
        if not m:
            return expr
        close = close_of(expr, m.end() - 1, '{}')
        returns = ' . '.join(re.findall(r'\breturn\b([^;]*);', expr[m.end():close]) or [' 0 '])
        # array_map( closure, $rows ): only what the closure returns reaches the result.
        am = re.search(r'array_map\s*\(\s*$', expr[:m.start()])
        if am:
            expr = expr[:am.start()] + returns + expr[close_of(expr, expr.index('(', am.start())) + 1:]
        else:
            expr = expr[:m.start()] + returns + expr[close + 1:]


def sql_unsafe(f, expr, idx, depth=0, seen=None, safe=None):
    """Reason the expression is unsafe for the sink (SQL by default; safe = the calls that make a value safe), or None."""
    safe = safe or SQL_SAFE_CALLS
    seen = seen or set()
    expr = strip_calls(allow_listed(closures_to_returns(expr)), safe)
    # Row ids and class-constant lookups (self::TYPES[ $type ]) are not attacker text.
    expr = re.sub(r'\$\w+->(?:get_id\(\s*\)|id\b|ID\b)|\b(?:self|static|[A-Z]\w*)::[A-Z][A-Z0-9_]*(?:\[[^\]]*\])*', ' 0 ', expr)
    if TAINT.search(expr):
        return 'request input'
    expr = strip_calls(expr, r'(?:\$this->|self::|static::|parent::)\w+')
    expr = strip_casts(expr)
    expr = safe_closure_calls(f, expr, idx, depth, seen, safe)
    expr = re.sub(r'\$wpdb->\w+(?!\s*\()', ' ', expr)
    for v in f.var_refs(expr):
        key = (f.rel, f.func_start(idx), v)
        if key in seen or depth > 6:
            continue
        seen = seen | {key}
        # `if ( ! in_array( $v, $allowed, true ) ) ...` before the use allow-lists the value.
        if re.fullmatch(r'\$\w+', v) and re.search(r'\bin_array\s*\(\s*' + re.escape(v) + r'\b', f.ns[f.func_start(idx):idx]):
            continue
        rhs = f.assignments(v, idx, with_pos=True)
        why = None
        for r, pos in rhs:
            why = why or sql_unsafe(f, r, pos, depth + 1, seen, safe)
        if not rhs:
            why = from_outside(f, v, idx, depth, seen, safe)
        if why:
            return '%s <- %s' % (v, why)
    return None


def from_outside(f, v, idx, depth, seen, safe):
    """A variable with no assignment: a closure use() var or a parameter. Follow it to the callers."""
    fn = f.enclosing(idx)
    if not fn or v.startswith(('$this->', 'self::', 'static::')):
        return '%s is not built in this function' % v if v.startswith('$') and not fn else None if fn else 'unknown'
    if re.search(r'\buse\s*\([^)]*' + re.escape(v) + r'\b', fn[4]):
        return sql_unsafe(f, v, fn[0], depth + 1, seen, safe)
    sig = fn[4][fn[4].index('(') + 1:]
    params = [sig[a:b] for a, b in split_args(sig[:close_of('(' + sig, 0) - 1])]
    pos = next((i for i, prm in enumerate(params) if re.search(re.escape(v) + r'\b', prm)), None)
    if pos is None:
        return 'not built in this function'
    if re.match(r'\s*\??(?:int|float|bool)\s', params[pos]):
        return None
    if not fn[3]:
        return 'closure parameter'
    sites = 0
    for g in FILES:
        for m in re.finditer(r'(?:->|::|(?<![\w$>]))' + fn[3] + r'\s*\(', g.ns):
            if re.search(r'function\s*&?\s*$', g.ns[max(0, m.start() - 12):m.start()]):
                continue
            args, _ = g.call_args(m.end() - 1)
            sites += 1
            if pos < len(args):
                why = sql_unsafe(g, g.ns[args[pos][0]:args[pos][1]], m.start(), depth + 1, seen, safe)
                if why:
                    return 'parameter of %s(), %s:%d passes %s' % (fn[3], g.rel, g.line(m.start()), why)
    return None if sites else 'parameter of %s() with no caller found' % fn[3]


def tainted(f, expr, idx, depth=0, seen=None):
    seen = seen or set()
    expr = re.sub(r"\$\w+(?:\[[^\]]*\])*\[\s*'tmp_name'\s*\](?:\[[^\]]*\])*", ' 0 ', expr)
    expr = strip_calls(expr, TAINT_SAFE)
    if TAINT.search(expr):
        return True
    if depth > 3:
        return False
    for v in f.var_refs(expr):
        if v in seen:
            continue
        if any(tainted(f, r, pos, depth + 1, seen | {v}) for r, pos in f.assignments(v, idx, with_pos=True)):
            return True
    return False


def allow_listed_callee(f, v, idx):
    """An in_array() / isset() / array_key_exists() check on the callee or a variable it is built from."""
    if not re.fullmatch(r'\$\w+', v):
        return False
    fn = f.enclosing(idx)
    body = f.ns[fn[1]:fn[2]] if fn else f.ns
    chain = {v} | {x for r in f.assignments(v, idx) for x in f.var_refs(r)}
    return bool(re.search(r'\b(?:in_array|isset|array_key_exists)\s*\([^;]*?(?:' + '|'.join(re.escape(x) for x in chain) + r')\b', body))


def string_callee(f, v, idx):
    """Why `$v( ... )` calls a function whose name is built from a string (rule text, a
    parameter) with no allow-list check in the function (the #672 shape), or None."""
    fn = f.enclosing(idx)
    body = f.ns[fn[1]:fn[2]] if fn else f.ns
    rhs = f.assignments(v, idx)
    callable_rhs = r'\s*(?:static\s+)?(?:function|fn)\b|\s*([\'"])\s*\1\s*$|\s*(?:\[|array\s*\()\s*(?:\$this|self::class|static::class|__CLASS__|[\'"])'
    if not rhs:
        sig = fn[4] if fn else ''
        if not fn or not fn[3] or not re.search(re.escape(v) + r'\b', sig):
            return None
        params = [sig[a:b] for a, b in split_args(sig[sig.index('(') + 1:close_of(sig, sig.index('('))])]
        pos = next((i for i, prm in enumerate(params) if re.search(re.escape(v) + r'\b', prm)), None)
        if pos is None:
            return None  # a closure use() var: a closure defined by this code
        for g in FILES:
            for c in re.finditer(r'(?:->|::|(?<![\w$>]))' + fn[3] + r'\s*\(', g.ns):
                if re.search(r'function\s*&?\s*$', g.ns[max(0, c.start() - 12):c.start()]):
                    continue
                args, _ = g.call_args(c.end() - 1)
                if pos < len(args) and not re.match(callable_rhs, g.ns[args[pos][0]:args[pos][1]]):
                    return 'callable parameter of %s(), %s:%d passes a computed name' % (fn[3], g.rel, g.line(c.start()))
        return None
    if all(re.match(callable_rhs, r) for r in rhs) or allow_listed_callee(f, v, idx):
        return None
    return 'function name built from a string with no in_array()/isset() allow-list'


# ------------------------------------------------------------------ PHP rules

def public_allow():
    src = open(ROUTE_LINT, encoding='utf-8').read()
    block = re.search(r'\$public_allow\s*=\s*\[(.*?)\];', src, re.S).group(1)
    return [re.compile(m) for m in re.findall(r"'#(.*?)#[a-z]*'", block)]


def php_rules(f, funcs, emit):
    ns, cc = f.ns, f.cc

    # Routes.
    for m in re.finditer(r'\bregister_rest_route\s*\(', ns):
        args, close = f.call_args(m.end() - 1)
        lo, _ = f.func_body(m.start())
        if 'permission_callback' not in cc[m.start():close] and 'permission_callback' not in cc[lo:m.start()]:
            emit(m.start(), 'ROUTE_NO_PERMISSION')
    for m in re.finditer(r"permission_callback['\"]\s*=>\s*(?:'__return_true'|\"__return_true\"|(?:static\s+)?function\s*\([^)]*\)\s*(?:use\s*\([^)]*\)\s*)?\{\s*return\s+true\s*;\s*\}|fn\s*\([^)]*\)\s*=>\s*true\b)", cc):
        emit(m.start(), 'ROUTE_PUBLIC_CALLBACK')
    if not f.rel.endswith('Permissions/Public_Access.php'):
        allow = public_allow()
        for m in re.finditer(r'\bPublic_Access\b', ns):
            if re.match(r'\s*use\b', ns[ns.rfind('\n', 0, m.start()) + 1:]):
                continue
            call = None
            for c in re.finditer(r'(?:->route|\bregister_rest_route)\s*\(', ns[:m.start()]):
                if close_of(ns, c.end() - 1) > m.start():
                    call = c
            path = None
            if call:
                args, _ = f.call_args(call.end() - 1)
                if len(args) > 1:
                    lit = re.fullmatch(r"\s*'([^']*)'\s*", cc[args[1][0]:args[1][1]])
                    path = lit and '/pm/v2/' + re.sub(r'\{(\w+)\}', r'(?P<\1>\\d+)', lit.group(1)).lstrip('/')
            if not path or not any(r.search(path) for r in allow):
                emit(m.start(), 'ROUTE_PUBLIC_ACCESS')

    # SQL.
    for m in re.finditer(r'\$wpdb->(query|get_results|get_row|get_var|get_col)\s*\(', ns):
        args, _ = f.call_args(m.end() - 1)
        if not args:
            continue
        a, b = args[0]
        expr = ns[a:b].strip()
        if expr.startswith('$wpdb->prepare'):
            o = ns.index('(', a)
            inner, _ = f.call_args(o)
            # Fragments interpolated into the format string must be safe too (CVE-2025-8994 shape).
            why = inner and sql_unsafe(f, ns[inner[0][0]:inner[0][1]], m.start())
            if why:
                emit(m.start(), 'SQLI', 'in the prepare() format string: ' + why)
            continue
        why = sql_unsafe(f, expr, m.start())
        if why:
            emit(m.start(), 'SQLI', why)
    for m in re.finditer(r'(?:->|::)(?:whereRaw|orWhereRaw|orderByRaw|selectRaw|havingRaw|groupByRaw)\s*\(|\bDB::raw\s*\(', ns):
        args, _ = f.call_args(m.end() - 1)
        why = args and sql_unsafe(f, ns[args[0][0]:args[0][1]], m.start())
        if why:
            emit(m.start(), 'SQLI_RAW', why)

    # Object injection.
    for m in re.finditer(r'(?<![\w>:$])(?:maybe_)?unserialize\s*\(', ns):
        if re.search(r'\bfunction\s+&?$', ns[max(0, m.start() - 20):m.start()]):
            continue
        _, close = f.call_args(m.end() - 1)
        if re.search(r"'allowed_classes'\s*=>\s*false", cc[m.start():close]):
            continue
        emit(m.start(), 'OBJECT_INJECTION')

    # Dynamic calls from input: check the callable part only.
    for m in re.finditer(r'\bcall_user_func(?:_array)?\s*\(', ns):
        args, _ = f.call_args(m.end() - 1)
        callee = ns[args[0][0]:args[0][1]].strip() if args else ''
        if args and tainted(f, callee, m.start()) and not allow_listed_callee(f, callee, m.start()):
            emit(m.start(), 'DYNAMIC_CALL')
        elif re.fullmatch(r'\$\w+', callee) and string_callee(f, callee, m.start()):
            emit(m.start(), 'DYNAMIC_CALL', string_callee(f, callee, m.start()))
    for m in re.finditer(r'\$\$(\w+)|\$\{\s*(\$\w+)|\bnew\s+(\$\w+)|(?:->|::)(\$\w+)\s*\(|->\{\s*(\$\w+)[^}]*\}\s*\(|(?<![\w$>:\\])(\$\w+)\s*\(', ns):
        callee = next(g for g in m.groups() if g)
        callee = callee if callee.startswith('$') else '$' + callee
        if callee != '$this' and tainted(f, callee, m.start()) and not allow_listed_callee(f, callee, m.start()):
            emit(m.start(), 'DYNAMIC_CALL')
        elif m.group(6) and string_callee(f, callee, m.start()):
            emit(m.start(), 'DYNAMIC_CALL', string_callee(f, callee, m.start()))

    # Secrets and user objects in responses.
    for m in re.finditer(r"->(user_pass|user_activation_key)\b|\[\s*['\"](user_pass|user_activation_key)['\"]\s*\](?!\s*(?:\.|\?\?)?=[^=>])|\bSELECT\b[^;]*?\b(user_pass|user_activation_key)\b", cc):
        stmt = cc[max(cc.rfind(';', 0, m.start()), cc.rfind('{', 0, m.start())) + 1:m.start()]
        if re.search(r'\b(unset|isset|empty|array_key_exists)\s*\(\s*$', stmt) or re.search(r'\bunset\s*\(', stmt):
            continue
        emit(m.start(), 'SECRET_EXPOSURE')
    user_src = r'(?:get_userdata|get_user_by|wp_get_current_user|get_users)\s*\(|\bnew\s+\\?WP_User\s*\('
    sink = r'(?:=>|\breturn\b|setMetaValue\s*\(\s*\'[^\']*\'\s*,|wp_send_json(?:_success|_error)?\s*\(|rest_ensure_response\s*\(|new\s+\\?WP_REST_Response\s*\(|_response\s*\()\s*'
    for m in re.finditer(sink + r'(' + user_src + r'|\$\w+\s*[,;)\]]|\$\w+\s*$)', cc, re.M):
        val = m.group(1)
        if m.group(0).lstrip().startswith('return'):
            sig = ns[f.func_start(m.start()):ns.find('{', f.func_start(m.start()))]
            if 'WP_REST_Request' not in sig and '$request' not in sig:
                continue
        if re.match(user_src, val):
            close = close_of(ns, ns.index('(', m.start(1)))
            hit = not re.match(r'\s*(->|\[)', ns[close + 1:]) and "'fields'" not in cc[m.start(1):close]
        else:
            var = re.match(r'\$\w+', val).group(0)
            hit = any(re.match(r'\s*\(?\s*(?:' + user_src + r')', r) and 'fields' not in r for r in f.assignments(var, m.start()))
        if hit:
            emit(m.start(), 'USER_OBJECT_EXPOSURE')
    for m in re.finditer(r"['\"]sslverify['\"]\s*=>\s*(?:false|0)\b", cc):
        emit(m.start(), 'SSL_VERIFY_OFF')

    # Options by key.
    for m in re.finditer(r'\b(?:update_option|delete_option|add_option|update_site_option|delete_site_option)\s*\(', ns):
        args, _ = f.call_args(m.end() - 1)
        name = ns[args[0][0]:args[0][1]] if args else ''
        if not re.match(r'\s*[\'"]', name) and tainted(f, name, m.start()):
            emit(m.start(), 'OPTION_UPDATE')

    # Files.
    for m in re.finditer(r'(?<![\w>:$])(?<!function )(move_uploaded_file|file_put_contents|fopen|unlink|wp_delete_file|readfile|file_get_contents|copy|rename|rmdir)\s*\(', ns):
        args, _ = f.call_args(m.end() - 1)
        which = {'move_uploaded_file': [1], 'copy': [0, 1], 'rename': [0, 1]}.get(m.group(1), [0])
        if any(i < len(args) and tainted(f, ns[args[i][0]:args[i][1]], m.start()) for i in which):
            emit(m.start(), 'FILE_PATH')
    if not f.rel.endswith('core/File_System/File_System.php') or f.label != 'free':
        for m in re.finditer(r'\b(?:wp_handle_upload|wp_handle_sideload|media_handle_upload|media_handle_sideload)\s*\(', ns):
            emit(m.start(), 'FILE_STORE')
        for m in re.finditer(r'\bwp_upload_dir\s*\(', ns):
            lo, hi = f.func_body(m.start())
            if re.search(r'\b(?:file_put_contents|fopen|copy|move_uploaded_file)\s*\(|->put_contents\s*\(', ns[lo:hi]):
                emit(m.start(), 'FILE_STORE')

    # CSRF on admin-ajax / admin-post handlers.
    for m in re.finditer(r"\badd_action\s*\(\s*'((?:wp_ajax_|admin_post_)(?:nopriv_)?\w*)'", cc):
        args, _ = f.call_args(cc.index('(', m.start()))
        if len(args) < 2:
            continue
        cb = cc[args[1][0]:args[1][1]]
        bodies = []
        if re.search(r'\bfunction\b|\bfn\b', cb):
            bodies.append((f, ns.index('(', args[1][0]) if 'function' in cb else args[1][0], args[1][1]))
        else:
            names = re.findall(r"'(\w+)'", cb)
            for g, idx in (funcs.get(names[-1], []) if names else []):
                if g is f or not any(x is f for x, _ in funcs.get(names[-1], [])):
                    bodies.append((g,) + g.func_body(idx + 8))
                    break
        text = ''
        for g, lo, hi in bodies:
            text += g.cc[lo:hi]
            for c in re.findall(r'(?:\$this->|self::|static::)(\w+)\s*\(', g.ns[lo:hi]):
                for h, j in funcs.get(c, []):
                    if h is g:
                        a, b = g.func_body(j + 8)
                        text += g.cc[a:b]
        if not (re.search(r'\b(?:check_ajax_referer|wp_verify_nonce|check_admin_referer)\s*\(', text) and re.search(r'\b(?:current_user_can|user_can|is_super_admin)\s*\(', text)):
            emit(m.start(), 'CSRF_HANDLER', m.group(1) + ('' if bodies else ': handler not found'))

    # CSV.
    for m in re.finditer(r'(?<![\w>:$])fputcsv\s*\(', ns):
        lo, hi = f.func_body(m.start())
        if not f.func_name(m.start()).endswith('_fputcsv') and not re.search(r'\[=\+\\-@', f.cc[lo:hi]):
            emit(m.start(), 'CSV_INJECTION')

    # Templates.
    if re.search(r'(^|/)views/', f.rel):
        for m in re.finditer(r'<\?=|\becho\b|\bprint\b|\b(?:printf|vprintf)\s*\(', ns):
            end = ns.find(';', m.end())
            q = ns.find('?>', m.end())
            end = q if 0 <= q < end or end < 0 else end
            expr = ns[m.end():end]
            if m.group(0).startswith(('printf', 'vprintf')):
                args = split_args(ns[m.end():close_of(ns, m.end() - 1)])
                expr = ' '.join(ns[m.end() + a:m.end() + b] for a, b in args[1:])
            why = sql_unsafe(f, expr, m.start(), safe=ESC_CALLS)
            if why:
                emit(m.start(), 'XSS_PHP_VIEW', why)


# ------------------------------------------------------------------ JS / CI rules

def js_rules(rel, src, emit):
    nl = [m.start() for m in re.finditer('\n', src)]
    line = lambda i: bisect.bisect_left(nl, i) + 1
    for m in re.finditer(r'dangerouslySetInnerHTML\s*=\s*\{\{|\.innerHTML\s*=(?!=)|\binsertAdjacentHTML\s*\(', src):
        if m.group(0).startswith('danger'):
            o = m.end() - 1
            expr = src[o + 1:close_of(src, o, '{}')]
            expr = expr.split('__html', 1)[-1].lstrip(' :\n')
        else:
            end = src.find('\n', m.end())
            expr = src[m.end():end if end > 0 else len(src)]
        if SANITIZERS_JS.search(expr):
            continue
        ident = re.fullmatch(r'\s*([\w.]+)\s*,?\s*', expr)
        if ident:
            d = re.search(r'\b(?:const|let|var)\s+' + re.escape(ident.group(1).split('.')[0]) + r'\b\s*=([\s\S]{0,400})', src)
            if d and SANITIZERS_JS.search(d.group(1)):
                continue
        emit(rel, line(m.start()), 'XSS_REACT', None, src)


CI_SRC = re.compile(r'\$\{\{\s*(?:github\.event\.inputs\.|inputs\.|github\.head_ref|github\.event\.(?:pull_request\.(?:title|body|head\.ref|head\.label)|issue\.(?:title|body)|comment\.body|review\.body|head_commit\.message|commits))')


def ci_rules(rel, src, emit):
    lines = src.split('\n')
    k = 0
    while k < len(lines):
        m = re.match(r'^(\s*)(?:-\s+)?run:\s*(.*)$', lines[k])
        if not m:
            k += 1
            continue
        block = [(k, m.group(2))]
        if re.match(r'^[|>][-+0-9]*\s*$', m.group(2)):
            indent = len(m.group(1))
            j = k + 1
            while j < len(lines) and (not lines[j].strip() or len(lines[j]) - len(lines[j].lstrip()) > indent):
                block.append((j, lines[j]))
                j += 1
        for j, text in block:
            if CI_SRC.search(text):
                emit(rel, j + 1, 'CI_SCRIPT_INJECTION', None, src)
        k += len(block)


# ------------------------------------------------------------------ scan

def walk(root):
    for d, dirs, files in os.walk(root):
        rel_d = os.path.relpath(d, root)
        dirs[:] = [x for x in dirs if x not in SKIP_DIRS and not (rel_d == '.' and x in SKIP_TOP) and not x.startswith('.')]
        for name in files:
            yield os.path.join(d, name), os.path.normpath(os.path.join(rel_d, name)).replace(os.sep, '/')


def scan(roots):
    findings = []
    for root in roots:
        label = 'pro' if os.path.exists(os.path.join(root, 'cpm-pro.php')) else 'free'

        def add(rel, line, cls, extra, src):
            text = src.split('\n')[line - 1].strip() if src else ''
            findings.append({
                'path': os.path.relpath(os.path.join(root, rel)), 'line': line, 'class': cls,
                'msg': MSG[cls] + (' (%s)' % extra if extra else ''),
                'key': '%s:%s' % (label, rel), 'code': re.sub(r'\s+', ' ', text)[:200],
            })

        php, funcs = [], {}
        for path, rel in walk(root):
            if path.endswith('.php'):
                f = Php(path, rel, open(path, encoding='utf-8', errors='replace').read())
                f.label = label
                php.append(f)
                for m in re.finditer(r'\bfunction\s+&?(\w+)\s*\(', f.ns):
                    funcs.setdefault(m.group(1), []).append((f, m.start()))
            elif re.search(r'\.(jsx?|mjs)$', path) and '/views/assets/src/' in '/' + rel:
                js_rules(rel, open(path, encoding='utf-8', errors='replace').read(), add)
        FILES[:] = php
        for f in php:
            php_rules(f, funcs, lambda idx, cls, extra=None, f=f: add(f.rel, f.line(idx), cls, extra, f.src))
        wf = os.path.join(root, '.github', 'workflows')
        for name in sorted(os.listdir(wf)) if os.path.isdir(wf) else []:
            if name.endswith(('.yml', '.yaml')):
                ci_rules('.github/workflows/' + name, open(os.path.join(wf, name), encoding='utf-8').read(), add)
    seen, out = set(), []
    for x in findings:
        sig = (x['path'], x['line'], x['class'])
        if sig not in seen:
            seen.add(sig)
            out.append(x)
    return out


def main(argv):
    roots = argv[1:] or ['.']
    labels = {'pro' if os.path.exists(os.path.join(r, 'cpm-pro.php')) else 'free' for r in roots}
    base = json.load(open(BASELINE, encoding='utf-8')) if os.path.exists(BASELINE) else []
    accepted = {(b['key'], b['class'], b['code']) for b in base}
    findings = scan(roots)
    found = {(x['key'], x['class'], x['code']) for x in findings}
    new = [x for x in findings if (x['key'], x['class'], x['code']) not in accepted]
    for x in new:
        print('%s:%d: [%s] %s' % (x['path'], x['line'], x['class'], x['msg']))
    for b in base:
        if b['key'].split(':')[0] in labels and (b['key'], b['class'], b['code']) not in found:
            print('note: baseline entry no longer matches, remove it: %s [%s] %s' % (b['key'], b['class'], b['code']))
    print('security-lint: %d findings, %d new, %d baselined' % (len(findings), len(new), len(findings) - len(new)))
    return 1 if new else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
