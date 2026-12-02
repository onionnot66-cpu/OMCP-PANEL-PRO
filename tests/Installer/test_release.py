import hashlib
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location('release', Path(__file__).resolve().parents[2] / 'scripts/omcp-release.py')
release = importlib.util.module_from_spec(spec)
spec.loader.exec_module(release)


class ReleaseVerificationTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.revision = 'a' * 40
        files = {}
        for name in release.FILES:
            (self.root / name).write_bytes(b'fixture')
            files[name] = {'sha256': hashlib.sha256(b'fixture').hexdigest(), 'size': 7}
        self.manifest = {'schema': 1, 'revision': self.revision, 'files': files}
        self.save_manifest()

    def save_manifest(self):
        path = self.root / 'release.json'
        path.write_text(json.dumps(self.manifest))
        self.checksum = release.sha(path)

    def verify(self):
        return release.verify(self.root, self.revision, self.checksum)

    def test_revision_and_integrity(self):
        self.verify()
        with self.assertRaises(ValueError):
            release.verify(self.root, 'b' * 40, self.checksum)
        (self.root / 'assets.zip').write_bytes(b'changed')
        with self.assertRaises(ValueError):
            self.verify()

    def test_reject_link(self):
        (self.root / 'assets.zip').unlink()
        (self.root / 'assets.zip').symlink_to(self.root / 'omcp-connect-linux-amd64')
        with self.assertRaises(ValueError):
            self.verify()

    def test_reject_manifest_replacement_and_extra_file(self):
        (self.root / 'release.json').write_text('{}')
        with self.assertRaises(ValueError):
            self.verify()
        self.manifest['files']['../escape'] = {}
        self.save_manifest()
        with self.assertRaises(ValueError):
            self.verify()


if __name__ == '__main__':
    unittest.main()
