"""Local SVN integration checks for the resumable WordPress.org publisher."""

import importlib.util
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

SCRIPT = Path(__file__).resolve().parents[1] / 'scripts/deploy-wordpress-svn.py'
spec = importlib.util.spec_from_file_location('wordpress_svn', SCRIPT)
publisher = importlib.util.module_from_spec(spec)
spec.loader.exec_module(publisher)


def command(*args):
    return subprocess.run(args, text=True, capture_output=True, check=True).stdout


class DeploySvnTest(unittest.TestCase):
    def setUp(self):
        self.root = Path(tempfile.mkdtemp(prefix='wp-carve-svn-test-'))
        self.repo = self.root / 'repo'
        self.dist = self.root / 'dist'
        self.assets = self.root / 'assets'
        self.dist.mkdir()
        self.assets.mkdir()
        command('svnadmin', 'create', str(self.repo))
        self.url = self.repo.as_uri()
        for path in ('trunk', 'tags', 'assets'):
            command('svn', 'mkdir', f'{self.url}/{path}', '-m', 'Initial repository')
        old = self.root / 'old'
        old.mkdir()
        (old / 'readme.txt').write_text('Stable tag: 0.1.14\n')
        (old / 'carve-markup.php').write_text('<?php // old\n')
        (old / 'entry').write_text('old file\n')
        (old / 'legacy').mkdir()
        (old / 'legacy' / 'old.txt').write_text('old nested file\n')
        command('svn', 'import', str(old), f'{self.url}/trunk', '-m', 'Old trunk')
        command('svn', 'copy', f'{self.url}/trunk', f'{self.url}/tags/0.1.14', '-m', 'Old tag')
        (self.dist / 'readme.txt').write_text('Stable tag: 0.2.0\n')
        (self.dist / 'carve-markup.php').write_text('<?php // new\n')
        (self.dist / 'entry').mkdir()
        (self.dist / 'entry' / 'nested.txt').write_text('new nested file\n')
        (self.dist / 'legacy').write_text('new file\n')
        for index in range(625):
            target = self.dist / 'src' / f'part-{index:04}.php'
            target.parent.mkdir(exist_ok=True)
            target.write_text(f'<?php // part {index}\n')
        (self.assets / 'icon.png').write_bytes(b'new-icon')
        self.start_revision = int(command('svnlook', 'youngest', str(self.repo)))

    def upload(self):
        args = ['publisher', '--url', self.url, '--version', '0.2.0',
                '--dist', str(self.dist), '--assets', str(self.assets)]
        with patch.object(sys, 'argv', args):
            publisher.main()

    def assert_visitor_states(self):
        last = int(command('svnlook', 'youngest', str(self.repo)))
        for revision in range(self.start_revision + 1, last + 1):
            stable = command('svn', 'cat', '-r', str(revision), f'{self.url}/trunk/readme.txt')
            if 'Stable tag: 0.1.14' in stable:
                self.assertIn('old', command('svn', 'cat', '-r', str(revision),
                                             f'{self.url}/tags/0.1.14/carve-markup.php'))
            else:
                self.assertIn('Stable tag: 0.2.0', stable)
                self.assertIn('new', command('svn', 'cat', '-r', str(revision),
                                             f'{self.url}/tags/0.2.0/carve-markup.php'))
                self.assertIn('Stable tag: 0.2.0', command('svn', 'cat', '-r', str(revision),
                                             f'{self.url}/tags/0.2.0/readme.txt'))
            paths = command('svnlook', 'changed', '-r', str(revision), str(self.repo)).splitlines()
            self.assertLessEqual(len(paths), 300)

    def test_first_upload_and_repeat(self):
        self.upload()
        self.assert_visitor_states()
        revision = command('svnlook', 'youngest', str(self.repo))
        self.upload()
        self.assertEqual(revision, command('svnlook', 'youngest', str(self.repo)))

    def test_interrupted_upload_resumes(self):
        original = publisher.Svn.run
        committed = 0

        def interrupt(svn, *args, **kwargs):
            nonlocal committed
            result = original(svn, *args, **kwargs)
            if args[0] == 'commit':
                committed += 1
                if committed == 1:
                    raise RuntimeError('Simulated lost commit response')
            return result

        with patch.object(publisher.Svn, 'run', interrupt):
            # The uploader treats an ambiguous commit reply as retryable.
            self.upload()
        self.assertGreater(committed, 0)
        self.assert_visitor_states()
        self.upload()

    def test_rejected_commit_reports_no_progress(self):
        original = publisher.Svn.run

        def reject_commit(svn, *args, **kwargs):
            if args[0] == 'commit':
                raise RuntimeError('Rejected by server hook')
            return original(svn, *args, **kwargs)

        with patch.object(publisher.Svn, 'run', reject_commit):
            with self.assertRaisesRegex(RuntimeError, 'Rejected by server hook'):
                self.upload()

    def test_resume_after_staging_copy_and_after_final_move(self):
        original = publisher.copy_or_move
        for action in ('copy', 'move'):
            triggered = False

            def interrupt(svn, operation, source, target):
                nonlocal triggered
                original(svn, operation, source, target)
                if operation == action and not triggered:
                    triggered = True
                    raise RuntimeError(f'Simulated stop after {action}')

            with patch.object(publisher, 'copy_or_move', interrupt):
                with self.assertRaisesRegex(RuntimeError, 'Simulated stop'):
                    self.upload()
            self.assertTrue(triggered)
            self.assert_visitor_states()
        self.upload()
        self.assert_visitor_states()

    def test_different_existing_tag_is_refused(self):
        command('svn', 'copy', f'{self.url}/trunk', f'{self.url}/tags/0.2.0', '-m', 'Wrong tag')
        with self.assertRaisesRegex(RuntimeError, 'different files'):
            self.upload()
        self.assertEqual('Stable tag: 0.1.14\n',
                         command('svn', 'cat', f'{self.url}/trunk/readme.txt'))


if __name__ == '__main__':
    unittest.main()
