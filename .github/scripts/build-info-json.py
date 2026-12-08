#!/usr/bin/env python3
"""Genera info.json (formato JSON de Plugin Update Checker) para una release.

Variables de entorno: GITHUB_REF_NAME (tag, ej. v1.1.1) y GITHUB_REPOSITORY
(usuario/repo). Argumentos: plugin PHP, README.md y archivo de salida.
El JSON se arma con json.dump, nunca con texto concatenado, para que un
carácter raro en el README no deje un info.json inválido.
"""
import html
import json
import os
import re
import sys
from datetime import datetime, timezone


def header(text, key):
    # Lee un campo del encabezado del plugin ("Version:", "Requires PHP:", etc.)
    m = re.search(r'^[ \t/*#@]*' + re.escape(key) + r':[ \t]*(.+?)\s*$', text, re.M)
    return m.group(1) if m else None


def inline(text):
    # Escapa primero y despues convierte el Markdown en linea (codigo, negrita, enlaces)
    t = html.escape(text, quote=False)
    t = re.sub(r'`([^`]*)`', r'<code>\1</code>', t)
    t = re.sub(r'\*\*([^*]+)\*\*', r'<strong>\1</strong>', t)
    t = re.sub(r'\[([^\]]+)\]\((https?://[^\s)"<>]+)\)', r'<a href="\2">\1</a>', t)
    return t


def changelog_html(readme, version):
    # Toma la sección "### <version>" del changelog y la convierte en HTML simple.
    m = re.search(r'^###\s+' + re.escape(version) + r'\s*$(.*?)(?=^#{2,3}\s|\Z)', readme, re.M | re.S)
    if not m:
        return None
    items, current = [], None
    for line in m.group(1).splitlines():
        if re.match(r'^\s*-\s+', line):
            current = re.sub(r'^\s*-\s+', '', line).strip()
            items.append(current)
        elif line.strip() and current is not None and line.startswith(' '):
            items[-1] += ' ' + line.strip()
    if not items:
        return None
    esc = [inline(i) for i in items]
    return '<h4>' + html.escape(version) + '</h4><ul>' + ''.join('<li>' + i + '</li>' for i in esc) + '</ul>'


def main():
    plugin_file, readme_file, out_file = sys.argv[1:4]
    tag = os.environ['GITHUB_REF_NAME']
    repo = os.environ['GITHUB_REPOSITORY']
    version = tag[1:] if tag.startswith('v') else tag

    plugin = open(plugin_file, encoding='utf-8').read()
    readme = open(readme_file, encoding='utf-8').read()

    changelog = changelog_html(readme, version)
    if not changelog:
        # Sin entrada en el changelog no se publica: mejor fallar que dejar notas vacias
        sys.stderr.write("::error::README.md no tiene la seccion '### %s' del changelog con al menos una viñeta.\n" % version)
        sys.exit(1)

    info = {
        'name': header(plugin, 'Plugin Name') or 'UiCore Updates',
        'slug': 'uicore-updates',
        'version': version,
        'download_url': 'https://github.com/%s/releases/download/%s/uicore-updates.zip' % (repo, tag),
        'homepage': header(plugin, 'Plugin URI') or 'https://github.com/' + repo,
        'author': header(plugin, 'Author') or 'Dox Studio',
        'author_homepage': header(plugin, 'Author URI'),
        'requires': header(plugin, 'Requires at least'),
        'tested': header(plugin, 'Tested up to'),
        'requires_php': header(plugin, 'Requires PHP'),
        'last_updated': datetime.now(timezone.utc).strftime('%Y-%m-%d %H:%M:%S'),
        'sections': {
            'description': html.escape(header(plugin, 'Description') or '', quote=False),
            'changelog': changelog,
        },
    }
    # Los campos opcionales que el encabezado no trae se omiten, no van vacíos
    info = {k: v for k, v in info.items() if v}

    with open(out_file, 'w', encoding='utf-8') as f:
        json.dump(info, f, ensure_ascii=False, indent=2)
        f.write('\n')


if __name__ == '__main__':
    main()
