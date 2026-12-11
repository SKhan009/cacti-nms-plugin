#!/usr/bin/env python3
"""Command-line entry point for the shared ICCT NMS installer."""
from pathlib import Path
import runpy

if __name__ == '__main__':
    source = Path(__file__).resolve().parent
    if ".local/share/Trash/files" in source.as_posix():
        raise SystemExit("Installation stopped: source is in Trash. Extract a fresh archive outside Trash.")
    plugin = source if (source / 'setup.php').is_file() else source / 'icct_nms'
    launcher = plugin / 'installation/cli/launcher.py'
    if not launcher.is_file():
        raise SystemExit("Installation stopped: incomplete plugin source; missing " + str(launcher))
    runpy.run_path(str(launcher), run_name='__main__')
