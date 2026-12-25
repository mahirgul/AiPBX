#!/usr/bin/env python3
"""Translation workflow for the AiPBX portal (web/lang/*.php).
See docs/translating.md.

    scripts/i18n.py export SIZE                 # en.php -> chunks: <dir>/en_NN.txt  ("idx<TAB>key<TAB>json-string"; import also takes "idx<TAB>json-string")
    scripts/i18n.py export-missing CODE SIZE   # only the strings lang/<code>.php lacks: <dir>/<code>_missing_NN.txt
    scripts/i18n.py import CODE FILE            # translated chunk (same format) -> <dir>/<code>.json, validated
    scripts/i18n.py status CODE                 # how many strings are done, which chunks are missing
    scripts/i18n.py build CODE "Language name"  # <dir>/<code>.json -> web/lang/<code>.php (English key order)
    scripts/i18n.py check [--strict] [CODE ...] # web/lang/<code>.php against English (CI; no code = every language; --strict: missing texts count too)

Validation on import: the index must exist, the placeholders (%s, %1$s, %d)
and the HTML tags must be the same as in English. "check" applies the same rules
to the language files themselves, e.g. to translations coming from Weblate
(docs/translating.md), and also reports keys English does not have.
"""
from html.parser import HTMLParser
import json, os, re, subprocess, sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
WEB = os.path.join(ROOT, 'web')
# Work files (chunks, progress); not part of the repository.
DIR = os.environ.get('I18N_WORK_DIR', os.path.join(ROOT, '.i18n-work'))
RE_LANG_CODE = re.compile(r'^[a-z]{2}(?:_[A-Z]{2}|-[A-Za-z0-9]{2,8})?\Z')
DANGEROUS_URL_SCHEME = re.compile(r'^\s*(?:javascript|vbscript|data)\s*:', re.I)


def valid_code(code):
    if not isinstance(code, str) or not RE_LANG_CODE.fullmatch(code):
        raise ValueError(f'invalid language code: {code!r}')
    return code


def _load_php_array(path):
    res = subprocess.run(
        ['php', '-r', 'echo json_encode(require $argv[1], JSON_UNESCAPED_UNICODE);', '--', path],
        capture_output=True, text=True, check=False,
    )
    if res.returncode != 0:
        raise RuntimeError(res.stderr.strip()[:200] or f'php exited {res.returncode}')
    data = json.loads(res.stdout)
    if not isinstance(data, dict):
        raise RuntimeError('PHP file did not return an associative array')
    return data


def load_en():
    return list(_load_php_array(os.path.join(WEB, 'lang', 'en.php')).items())


def load_db(code):
    """Progress of a language: the work file, else the existing lang/<code>.php."""
    code = valid_code(code)
    path = os.path.join(DIR, f'{code}.json')
    if os.path.exists(path):
        with open(path, encoding='utf-8') as f:
            return json.load(f)
    php = os.path.join(WEB, 'lang', f'{code}.php')
    if os.path.exists(php):
        return _load_php_array(php) or {}
    return {}


def placeholders(v):
    clean = v.replace('%%', '')
    return sorted(re.sub(r'%\d+\$', '%', m) for m in re.findall(r'%(?:\d+\$)?(?:\.\d+)?[bcdeEfFgGhHosuxX]', clean))


def brace_vars(v):
    return sorted(re.findall(r'\{[A-Za-z_][A-Za-z0-9_]*\}', v))


def duplicate_keys_in_php(path):
    """Detect duplicate top-level array keys in a lang/*.php file before PHP silently overwrites them."""
    seen = {}
    dups = []
    with open(path, encoding='utf-8') as fh:
        for lineno, line in enumerate(fh, 1):
            m = re.match(r"^\s*'((?:\\'|[^'])+)'\s*=>", line)
            if not m:
                continue
            key = m.group(1).replace("\\'", "'")
            if key in seen:
                dups.append((key, seen[key], lineno))
            else:
                seen[key] = lineno
    return dups


class _HtmlSigParser(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=False)
        self.events = []
        self.unsafe = []

    def handle_starttag(self, tag, attrs):
        t = tag.lower()
        clean_attrs = []
        for k, v in attrs:
            kl = (k or '').lower()
            val = '' if v is None else v
            if kl.startswith('on') or kl in ('srcdoc', 'formaction'):
                self.unsafe.append(f'forbidden attribute {kl} on <{t}>')
            if kl in ('href', 'src', 'action', 'xlink:href') and DANGEROUS_URL_SCHEME.match(val):
                self.unsafe.append(f'dangerous URL scheme in {kl} on <{t}>')
            clean_attrs.append((kl, val))
        clean_attrs.sort()
        self.events.append(('start', t, tuple(clean_attrs)))

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)
        self.events.append(('end', tag.lower(), ()))

    def handle_endtag(self, tag):
        self.events.append(('end', tag.lower(), ()))


def _parse_html(v):
    p = _HtmlSigParser()
    p.feed(v)
    p.close()
    return p.events, p.unsafe


def tags(v):
    events, _ = _parse_html(v)
    return sorted(t for _, t, _ in events)


def html_problems(orig, translated):
    """Compare HTML tags and attributes strictly against English, blocking event handlers & URL injection."""
    orig_events, _ = _parse_html(orig)
    tr_events, tr_unsafe = _parse_html(translated)
    if tr_unsafe:
        return '; '.join(tr_unsafe)
    orig_tags = sorted((kind, tag) for kind, tag, _ in orig_events)
    tr_tags = sorted((kind, tag) for kind, tag, _ in tr_events)
    if tr_tags != orig_tags:
        return f'HTML tags {tr_tags} != {orig_tags}'
    orig_attrs = sorted((tag, attrs) for kind, tag, attrs in orig_events if kind == 'start')
    tr_attrs = sorted((tag, attrs) for kind, tag, attrs in tr_events if kind == 'start')
    if tr_attrs != orig_attrs:
        return f'HTML attributes {tr_attrs} != {orig_attrs}'
    return ''


def php_str(v):
    return "'" + v.replace('\\', '\\\\').replace("'", "\\'") + "'"


def check(en, codes, strict=False):
    """Problems of web/lang/<code>.php against English; exit code 1 when any.

    A missing text shows the English one, so it is no problem for CI or a contribution in
    progress. strict counts it as one.
    """
    en_map = dict(en)
    problems = 0

    # Validate English source file itself for duplicate keys and unsafe HTML attributes/schemes.
    en_path = os.path.join(WEB, 'lang', 'en.php')
    en_errors = []
    for dup_key, first_ln, second_ln in duplicate_keys_in_php(en_path):
        en_errors.append(f'{dup_key}: duplicate key in en.php (lines {first_ln} and {second_ln})')
    for key, val in en_map.items():
        if not isinstance(val, str):
            en_errors.append(f'{key}: not a text')
            continue
        _, en_unsafe = _parse_html(val)
        if en_unsafe:
            en_errors.append(f'{key}: ' + '; '.join(en_unsafe))
    if en_errors:
        print(f'en: {len(en_map)} strings, {len(en_errors)} problem(s)')
        for e in en_errors:
            print('  ' + e)
        problems += len(en_errors)

    if not codes:
        codes = sorted(f[:-4] for f in os.listdir(os.path.join(WEB, 'lang')) if f.endswith('.php') and f != 'en.php')
    for code in codes:
        lang_path = os.path.join(WEB, 'lang', f'{code}.php')
        try:
            code = valid_code(code)
            lang_path = os.path.join(WEB, 'lang', f'{code}.php')
            db = _load_php_array(lang_path)
        except Exception as exc:
            print(f'{code}: lang/{code}.php does not return an array of texts {str(exc)[:200]}')
            problems += 1
            continue
        errors = []
        for dup_key, first_ln, second_ln in duplicate_keys_in_php(lang_path):
            errors.append(f'{dup_key}: duplicate key (lines {first_ln} and {second_ln})')
        for key, val in db.items():
            if key not in en_map:
                errors.append(f'{key}: not in en.php')
            elif not isinstance(val, str):
                errors.append(f'{key}: not a text')
            elif placeholders(val) != placeholders(en_map[key]):
                errors.append(f'{key}: placeholders {placeholders(val)} != {placeholders(en_map[key])}')
            elif (key.startswith('mailtpl.') or key == 'dynamic_routing.say_tpl_hint') and brace_vars(val) != brace_vars(en_map[key]):
                errors.append(f'{key}: template variables {brace_vars(val)} != {brace_vars(en_map[key])}')
            else:
                h_err = html_problems(en_map[key], val)
                if h_err:
                    errors.append(f'{key}: {h_err}')
        if strict:
            missing = [key for key in en_map if key not in db]
            errors += [f'{key}: missing' for key in missing]
        print(f'{code}: {len(db)}/{len(en)} strings, {len(errors)} problem(s)')
        for e in errors:
            print('  ' + e)
        problems += len(errors)
    sys.exit(1 if problems else 0)


def main():
    cmd = sys.argv[1] if len(sys.argv) > 1 else ''
    en = load_en()
    if cmd == 'check':
        args = sys.argv[2:]
        check(en, [a for a in args if a != '--strict'], '--strict' in args)
    os.makedirs(DIR, exist_ok=True)
    if cmd == 'export':
        size = int(sys.argv[2])
        for c in range(0, len(en), size):
            with open(os.path.join(DIR, f'en_{c // size:02d}.txt'), 'w', encoding='utf-8') as f:
                for i in range(c, min(c + size, len(en))):
                    f.write(f'{i}\t{en[i][0]}\t{json.dumps(en[i][1], ensure_ascii=False)}\n')
        print(f'{len(en)} strings in {(len(en) + size - 1) // size} chunks of {size} -> {DIR}')
    elif cmd == 'export-missing':
        code, size = valid_code(sys.argv[2]), int(sys.argv[3])
        db = load_db(code)
        todo = [i for i, (k, _) in enumerate(en) if k not in db]
        for c in range(0, len(todo), size):
            with open(os.path.join(DIR, f'{code}_missing_{c // size:02d}.txt'), 'w', encoding='utf-8') as f:
                for i in todo[c:c + size]:
                    f.write(f'{i}\t{en[i][0]}\t{json.dumps(en[i][1], ensure_ascii=False)}\n')
        print(f'{code}: {len(todo)} missing strings in {(len(todo) + size - 1) // size} chunk(s) -> {DIR}')
    elif cmd == 'import':
        code, src = valid_code(sys.argv[2]), sys.argv[3]
        db_path = os.path.join(DIR, f'{code}.json')
        db = load_db(code)
        errors, n = [], 0
        with open(src, encoding='utf-8') as fh:
            for ln, line in enumerate(fh, 1):
                line = line.rstrip('\n')
                if not line.strip():
                    continue
                try:
                    parts = line.split('\t')
                    idx_s, val_s = parts[0], parts[-1]
                    idx, val = int(idx_s), json.loads(val_s)
                except Exception as e:
                    errors.append(f'line {ln}: unreadable ({e}): {line[:80]}')
                    continue
                if not isinstance(val, str):
                    errors.append(f'line {ln}: translation value must be a JSON string')
                    continue
                if not (0 <= idx < len(en)):
                    errors.append(f'line {ln}: no string #{idx}')
                    continue
                key, orig = en[idx]
                if placeholders(val) != placeholders(orig):
                    errors.append(f'#{idx} {key}: placeholders {placeholders(val)} != {placeholders(orig)}')
                    continue
                h_err = html_problems(orig, val)
                if h_err:
                    errors.append(f'#{idx} {key}: {h_err}')
                    continue
                db[key] = val
                n += 1
        with open(db_path, 'w', encoding='utf-8') as out_fh:
            json.dump(db, out_fh, ensure_ascii=False, indent=0)
        print(f'{code}: imported {n}, rejected {len(errors)}, total {len(db)}/{len(en)}')
        for e in errors[:40]:
            print('  ' + e)
    elif cmd == 'status':
        code = valid_code(sys.argv[2])
        db = load_db(code)
        missing = [i for i, (k, _) in enumerate(en) if k not in db]
        print(f'{code}: {len(db)}/{len(en)} done, {len(missing)} missing')
        if missing:
            print('missing indexes (first 30):', missing[:30])
    elif cmd == 'build':
        code, name = valid_code(sys.argv[2]), sys.argv[3]
        db = load_db(code)
        lines = ['<?php', '/**',
                 f' * {name} translation strings — same keys as en.php.',
                 ' * A key missing here shows the English text (config.php::t()).',
                 ' * Corrections are welcome: see docs/translating.md.', ' */', 'return [']
        for key, _ in en:
            if key in db:
                lines.append(f'    {php_str(key)} => {php_str(db[key])},')
        lines.append('];')
        path = os.path.join(WEB, 'lang', f'{code}.php')
        with open(path, 'w', encoding='utf-8') as out_fh:
            out_fh.write('\n'.join(lines) + '\n')
        r = subprocess.run(['php', '-l', path], capture_output=True, text=True)
        print(r.stdout.strip(), f'({len(db)} strings)')
        if r.returncode != 0:
            print(r.stderr.strip(), file=sys.stderr)
            sys.exit(1)
    else:
        sys.exit(__doc__)


if __name__ == '__main__':
    main()
