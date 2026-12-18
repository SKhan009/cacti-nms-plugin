"""The embedded catalog never exposes an incomplete target after a failed build."""
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

import build_release
import host_platform


TARGET = dict(family='rhel', id='rhel', version='9.4', arch='x86_64')
OLD = dict(family='rhel', id='rhel', version='9.8', arch='aarch64')


def write_manifest(media, target):
    directory = media / 'packages'
    directory.mkdir(parents=True)
    (directory / 'bundle.json').write_text(json.dumps({'target': target}))


class CatalogPublication(unittest.TestCase):
    def test_complete_media_is_visible_only_after_successful_audit(self):
        with tempfile.TemporaryDirectory() as tmp:
            catalog = Path(tmp) / 'catalog'
            write_manifest(catalog, OLD)
            output = Path(tmp) / 'release.zip'
            report = dict(target=TARGET, runtime_tested=False)

            def build(staging, output, target):
                write_manifest(staging, target)
                self.assertIsNone(host_platform.matching_media(catalog, target))
                return report

            with patch.object(build_release, 'require_target'), patch.object(build_release, 'build', side_effect=build):
                self.assertEqual(build_release.build_catalog(catalog, output, TARGET), report)
            found = host_platform.matching_media(catalog, TARGET)
            self.assertEqual(found, catalog / 'rhel-9.4-x86_64')
            self.assertEqual(json.loads((found / 'audit.json').read_text()), report)
            self.assertEqual(host_platform.matching_media(catalog, OLD), catalog)

    def test_failed_build_never_publishes_partial_target(self):
        with tempfile.TemporaryDirectory() as tmp:
            catalog = Path(tmp) / 'catalog'
            write_manifest(catalog, OLD)

            def fail(staging, output, target):
                write_manifest(staging, target)
                raise ValueError('missing dependency')

            with patch.object(build_release, 'require_target'), patch.object(build_release, 'build', side_effect=fail):
                with self.assertRaisesRegex(ValueError, 'missing dependency'):
                    build_release.build_catalog(catalog, Path(tmp) / 'release.zip', TARGET)
            self.assertIsNone(host_platform.matching_media(catalog, TARGET))
            self.assertEqual(host_platform.matching_media(catalog, OLD), catalog)
            self.assertEqual(list(Path(tmp).iterdir()), [catalog])

    def test_existing_target_must_be_explicitly_audited_not_overwritten(self):
        with tempfile.TemporaryDirectory() as tmp:
            catalog = Path(tmp) / 'catalog'
            destination = catalog / 'rhel-9.4-x86_64'
            write_manifest(destination, TARGET)
            output = Path(tmp) / 'release.zip'
            with patch.object(build_release, 'require_target'), patch.object(build_release, 'build') as build:
                with self.assertRaisesRegex(ValueError, 'already exists'):
                    build_release.build_catalog(catalog, output, TARGET)
                build.assert_not_called()
                build_release.build_catalog(catalog, output, TARGET, existing=True)
                build.assert_called_once_with(destination, output, TARGET, existing=True)


if __name__ == '__main__':
    unittest.main()
