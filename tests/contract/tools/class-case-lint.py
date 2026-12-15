#!/usr/bin/env python3
"""Fail when PHP code names a plugin class with a different letter case than its file.

macOS and Windows file systems ignore case, Linux hosts do not: `use X\\task\\Helper`
for src/Task/Helper.php works locally and fatals in production. Reads the PSR-4
roots from each plugin's composer.json.

Usage: python3 class-case-lint.py <plugin-dir> [<plugin-dir> ...]
"""
import json
import os
import re
import subprocess
import sys

REF = re.compile(r'(?:^\s*use\s+|new\s+\\?|extends\s+\\?|implements\s+\\?|\\)((?:[A-Z][A-Za-z0-9_]*\\)+[A-Za-z0-9_]+)', re.M)


def roots(plugin):
    with open(os.path.join(plugin, 'composer.json')) as fh:
        psr4 = json.load(fh).get('autoload', {}).get('psr-4', {})
    # Longest prefix first, so WeDevs\PM\Core\ wins over WeDevs\PM\.
    return sorted(((ns, d if isinstance(d, str) else d[0]) for ns, d in psr4.items()), key=lambda x: -len(x[0]))


def tracked(plugin):
    out = subprocess.run(['git', '-C', plugin, 'ls-files'], capture_output=True, text=True, check=True).stdout
    return set(out.splitlines())


def main(plugins):
    repos = [(p, roots(p), tracked(p)) for p in plugins]
    bad = []

    for plugin, _, files in repos:
        for rel in sorted(files):
            if not rel.endswith('.php') or rel.startswith(('vendor/', 'node_modules/', 'plugins/', 'tests/')):
                continue
            if not os.path.isfile(os.path.join(plugin, rel)):
                continue
            with open(os.path.join(plugin, rel), errors='ignore') as fh:
                source = fh.read()
            for cls in set(REF.findall(source)):
                for _, prefixes, targets in repos:
                    hit = next(((ns, d) for ns, d in prefixes if cls.startswith(ns)), None)
                    if not hit:
                        continue
                    path = os.path.normpath(hit[1] + cls[len(hit[0]):].replace('\\', '/') + '.php')
                    if path not in targets:
                        match = next((t for t in targets if t.lower() == path.lower()), None)
                        if match:
                            bad.append(f'{plugin}/{rel}: {cls} -> file is {match}')
                    break

    for line in bad:
        print(line)
    print(f'{len(bad)} class name case mismatches')
    return 1 if bad else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:] or ['.']))
