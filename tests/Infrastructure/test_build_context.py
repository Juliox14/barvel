"""Guard the production image boundary without reading private local files."""
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[2]


class BuildContextTest(unittest.TestCase):
    def test_context_is_default_deny_with_only_runtime_inputs(self):
        lines = [line.strip() for line in (ROOT / '.dockerignore').read_text().splitlines()
                 if line.strip() and not line.startswith('#')]
        self.assertEqual(lines[0], '**')
        allowed = {line for line in lines if line.startswith('!')}
        for path in ['!app/**', '!config/**', '!public/**', '!deploy/runtime/**']:
            self.assertIn(path, allowed)
        for path in ['!storage/**', '!vendor/**', '!node_modules/**', '!tests/**',
                     '!docs/**', '!odd/**', '!design/**', '!.env']:
            self.assertNotIn(path, allowed)
        for path in ['app/Http/Controllers/Http/**', 'public/hot', 'public/build/**',
                     '**/*:Zone.Identifier', '**/.env*', 'bootstrap/cache/**']:
            self.assertIn(path, lines)

    def test_scheduler_locks_use_shared_database_cache(self):
        text = (ROOT / 'deploy/templates/app.env.example').read_text()
        self.assertIn('CACHE_STORE=database', text)


if __name__ == '__main__':
    unittest.main()
