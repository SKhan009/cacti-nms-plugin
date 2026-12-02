#!/usr/bin/env python3
"""Install standalone ICCT dependencies, without configuring the application."""
from pathlib import Path
import runpy
import sys

if __name__ == '__main__':
    cli = Path(__file__).resolve().parent / 'icct_nms/installation/cli'
    sys.path.insert(0, str(cli))
    runpy.run_path(str(cli / 'packages_only.py'), run_name='__main__')
