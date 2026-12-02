#!/usr/bin/env python3
"""Regenerate standalone Cacti exports from the plugin's current PHP definitions."""
import argparse
import hashlib
import json
from pathlib import Path
import subprocess
from xml.dom import minidom

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--php', default='php', help='PHP 8+ CLI executable')
args = parser.parse_args()
root = Path(__file__).resolve().parent.parent
manifest = {}
for protocol, count in [('ntp', 17), ('netflow', 10)]:
    source = f'icct_nms/protocols/{protocol}/services/{protocol}_templates.php'
    code = f'require "{source}"; echo icct_nms_{protocol}_template_xml();'
    raw = subprocess.check_output([args.php, '-r', code], cwd=root)
    document = minidom.parseString(raw)
    nodes = [node for node in document.documentElement.childNodes if node.nodeType == node.ELEMENT_NODE]
    assert document.documentElement.tagName == 'cacti'
    assert sum(node.tagName.startswith('hash_00') for node in nodes) == count
    tags = {node.tagName for node in document.getElementsByTagName('*')}
    for name in ['data_input_id', 'data_input_field_id', 'task_item_id', 'graph_templates']:
        for node in document.getElementsByTagName(name):
            for reference in (node.firstChild.nodeValue if node.firstChild else '').split('|'):
                if reference:
                    assert reference in tags, f'Unresolved {name}: {reference}'
    output = root / 'cacti-templates' / f'icct_nms_{protocol}_templates.xml'
    output.write_bytes(document.toprettyxml(indent='  ', encoding='UTF-8'))
    dependencies = [source, f'icct_nms/protocols/{protocol}/services/{protocol}_metrics.php']
    manifest[protocol] = {
        'file': output.name,
        'sha256': hashlib.sha256(output.read_bytes()).hexdigest(),
        'graph_templates': count,
        'sources': {file: hashlib.sha256((root / file).read_bytes()).hexdigest() for file in dependencies},
    }
    print(f'Validated {output.name}: {count} graphs and resolved template references')
(root / 'cacti-templates' / 'manifest.json').write_text(json.dumps(manifest, indent=2) + '\n')
