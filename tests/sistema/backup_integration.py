"""Backup/restore real em bases novas de testes, com autenticação e rejeição de adulteração."""
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
import uuid
from api_integration import ROOT, PHP_CMD

class Backup(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        source = json.loads((ROOT / 'qa/clinic-test-result.json').read_text())
        cls.source = Path(source['fixture']) / 'config/clinic.php'
        cls.fixture = Path(tempfile.mkdtemp(prefix='restore-', dir=ROOT / 'qa/test-runtime'))
        (cls.fixture / 'config').mkdir()
        cls.database = 'vortexis_v2_test_' + uuid.uuid4().hex[:10]
        subprocess.run(PHP_CMD + [str(ROOT / 'tests/sistema/fixture.php'), 'init', cls.database, str(cls.fixture), '4999'], check=True, capture_output=True)
        cls.key = cls.fixture / 'backup-key.txt'; cls.backup = cls.fixture / 'snapshot.vcb'
        cls.run_tool('keygen', str(cls.key))
        cls.run_tool('create', str(cls.backup), str(cls.key), str(cls.source))

    @classmethod
    def run_tool(cls, *args, ok=True):
        result = subprocess.run(PHP_CMD + [str(ROOT / 'scripts/backup.php'), *args], capture_output=True, text=True, encoding='utf-8')
        if ok and result.returncode: raise AssertionError(result.stderr + result.stdout)
        return result

    def test_01_encrypted_authenticated_snapshot(self):
        data = self.backup.read_bytes()
        self.assertTrue(data.startswith(b'VCBACKUP1\n'))
        for secret in [b'sigiloso-test', b'example.test', b'CREATE TABLE']:
            self.assertNotIn(secret, data)
        self.assertIn('autenticado', self.run_tool('verify', str(self.backup), str(self.key)).stdout)

    def test_02_modified_and_truncated_backup_rejected(self):
        raw = bytearray(self.backup.read_bytes()); raw[-30] ^= 1
        altered = self.fixture / 'altered.vcb'; altered.write_bytes(raw)
        self.assertNotEqual(self.run_tool('verify', str(altered), str(self.key), ok=False).returncode, 0)
        altered.write_bytes(raw[:100])
        self.assertNotEqual(self.run_tool('verify', str(altered), str(self.key), ok=False).returncode, 0)

    def test_03_wrong_key_rejected(self):
        wrong = self.fixture / 'wrong-key.txt'; self.run_tool('keygen', str(wrong))
        self.assertNotEqual(self.run_tool('verify', str(self.backup), str(wrong), ok=False).returncode, 0)

    def test_04_restore_and_verify_all_data(self):
        config = self.fixture / 'config/clinic.php'; keys = self.fixture / 'config/recovered.php'
        result = self.run_tool('restore', str(self.backup), str(self.key), str(config), str(keys))
        self.assertIn('concluída', result.stdout)
        result = subprocess.run(PHP_CMD + [str(ROOT / 'tests/sistema/verify_restore.php'), str(self.source), str(config), str(keys)], check=True, capture_output=True, text=True, encoding='utf-8')
        self.assertIn('Restaurado e conferido', result.stdout)
        (ROOT / 'qa/backup-test-result.json').write_text(json.dumps({'database': self.database, 'fixture': str(self.fixture), 'verification': result.stdout.strip()}, indent=2))

    def test_05_existing_database_never_overwritten(self):
        result = self.run_tool('restore', str(self.backup), str(self.key), str(self.fixture / 'config/clinic.php'), str(self.fixture / 'config/another.php'), ok=False)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('SEM TABELAS', result.stderr)

if __name__ == '__main__': unittest.main(argv=['backup_integration.py'], verbosity=2)
