"""Integração real PHP + SMTP TLS em loopback, com dados exclusivamente sintéticos.
Requer Python 3.10+, cryptography e PHP com OpenSSL. Não envia e-mails externos.
"""
import argparse
import datetime as dt
import email
import email.policy
import http.cookiejar
import ipaddress
import json
import os
from pathlib import Path
import shutil
import socket
import socketserver
import ssl
import subprocess
import tempfile
import threading
import time
import unittest
import urllib.error
import urllib.request

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import rsa
from cryptography.x509.oid import NameOID

ROOT = Path(__file__).resolve().parents[1]
ARGS = argparse.ArgumentParser()
ARGS.add_argument('--php', default='php')
PHP = ARGS.parse_args().php


def free_port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


class SMTPHandler(socketserver.StreamRequestHandler):
    def handle(self):
        def reply(text):
            self.wfile.write(text.encode('ascii') + b'\r\n')
            self.wfile.flush()
        reply('220 localhost test SMTP')
        auth_step = 0
        while True:
            line = self.rfile.readline(65536)
            if not line:
                return
            command = line.strip().upper()
            if auth_step:
                if auth_step == 1:
                    reply('334 UGFzc3dvcmQ6')
                    auth_step = 2
                else:
                    reply('235 Authentication successful')
                    auth_step = 0
            elif command.startswith(b'EHLO'):
                reply('250-localhost\r\n250 AUTH LOGIN')
            elif command.startswith(b'AUTH LOGIN'):
                reply('334 VXNlcm5hbWU6')
                auth_step = 1
            elif command.startswith((b'MAIL FROM:', b'RCPT TO:', b'RSET')):
                reply('250 OK')
            elif command == b'DATA':
                reply('354 End data with dot')
                parts = []
                while True:
                    part = self.rfile.readline(65536)
                    if part in (b'.\r\n', b''):
                        break
                    parts.append(part[1:] if part.startswith(b'..') else part)
                if self.server.reject:
                    reply('451 Temporary test failure')
                else:
                    self.server.messages.append(b''.join(parts))
                    reply('250 Message accepted')
            elif command == b'QUIT':
                reply('221 Bye')
                return
            else:
                reply('250 OK')


class TLSSMTP(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True
    reject = False
    messages = []

    def get_request(self):
        sock, address = super().get_request()
        sock.settimeout(10)
        return self.context.wrap_socket(sock, server_side=True), address


class ContactIntegration(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        runtime = ROOT / 'qa' / 'test-runtime'
        runtime.mkdir(parents=True, exist_ok=True)
        cls.fixture = Path(tempfile.mkdtemp(prefix='contact-', dir=runtime))
        (cls.fixture / 'public_html' / 'api').mkdir(parents=True)
        (cls.fixture / 'config').mkdir()
        shutil.copy2(ROOT / 'public_html/api/contact.php', cls.fixture / 'public_html/api/contact.php')
        shutil.copytree(ROOT / 'server', cls.fixture / 'server')
        key = rsa.generate_private_key(public_exponent=65537, key_size=2048)
        subject = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, 'localhost')])
        now = dt.datetime.now(dt.timezone.utc)
        cert = (x509.CertificateBuilder().subject_name(subject).issuer_name(subject)
                .public_key(key.public_key()).serial_number(x509.random_serial_number())
                .not_valid_before(now - dt.timedelta(days=1)).not_valid_after(now + dt.timedelta(days=1))
                .add_extension(x509.SubjectAlternativeName([x509.DNSName('localhost'), x509.IPAddress(ipaddress.ip_address('127.0.0.1'))]), critical=False)
                .add_extension(x509.BasicConstraints(ca=True, path_length=None), critical=True)
                .sign(key, hashes.SHA256()))
        cert_path, key_path = cls.fixture / 'cert.pem', cls.fixture / 'key.pem'
        cert_path.write_bytes(cert.public_bytes(serialization.Encoding.PEM))
        key_path.write_bytes(key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.TraditionalOpenSSL, serialization.NoEncryption()))
        cls.smtp = TLSSMTP(('127.0.0.1', 0), SMTPHandler)
        cls.smtp.context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        cls.smtp.context.load_cert_chain(cert_path, key_path)
        cls.thread = threading.Thread(target=cls.smtp.serve_forever, daemon=True)
        cls.thread.start()
        cls.port = free_port()
        cls.origin = f'http://127.0.0.1:{cls.port}'
        executable = Path(shutil.which(PHP) or PHP).resolve()
        command = [str(executable), '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', f'openssl.cafile={cert_path}']
        if os.name == 'nt':
            command += ['-d', f'extension_dir={executable.parent / "ext"}', '-d', 'extension=openssl']
        command += ['-S', f'127.0.0.1:{cls.port}', '-t', str(cls.fixture / 'public_html')]
        cls.log = (cls.fixture / 'php.log').open('wb')
        cls.process = subprocess.Popen(command, stdout=cls.log, stderr=cls.log, creationflags=getattr(subprocess, 'CREATE_NO_WINDOW', 0))
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', cls.port), timeout=.2):
                    break
            except OSError:
                if cls.process.poll() is not None:
                    raise RuntimeError('PHP não iniciou: ' + (cls.fixture / 'php.log').read_text())
                time.sleep(.05)
        else:
            raise RuntimeError('Tempo excedido ao iniciar PHP')

    @classmethod
    def tearDownClass(cls):
        cls.process.terminate()
        cls.process.wait(timeout=10)
        cls.log.close()
        cls.smtp.shutdown()
        cls.smtp.server_close()
        # Somente a pasta temporária criada por este teste pode ser removida.
        target = cls.fixture.resolve()
        allowed = (ROOT / 'qa/test-runtime').resolve()
        assert target.is_relative_to(allowed) and target != allowed
        shutil.rmtree(target)

    def setUp(self):
        self.smtp.reject = False
        self.smtp.messages.clear()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.config = {
            'enabled': True, 'allowed_origins': [self.origin],
            'recipient': 'recipient@example.test', 'from_email': 'sender@example.test', 'from_name': 'Vortexis Clinic Test',
            'smtp': {'host': '127.0.0.1', 'port': self.smtp.server_address[1], 'encryption': 'ssl', 'username': 'test', 'password': 'synthetic-password'},
            'rate_limit_secret': 'synthetic-test-key-' + 'x' * 32,
            'rate_limit_directory': str(self.fixture / 'var'), 'max_attempts_per_hour': 5,
        }
        self.save_config()
        (self.fixture / 'var').mkdir(exist_ok=True)
        (self.fixture / 'var/contact-rate.json').write_text('{}')
        self.payload = {'name': 'Pessoa de Teste', 'email': 'visitor@example.test', 'phone': '(11) 99999-9999', 'message': 'Mensagem sintética para testar a conexão.', 'website': ''}
        code, data = self.request()
        self.assertEqual(code, 200)
        self.payload['csrf'] = data['csrf']

    def save_config(self):
        encoded = json.dumps(self.config, ensure_ascii=True).replace('\\', '\\\\').replace("'", "\\'")
        (self.fixture / 'config/contact.php').write_text("<?php return json_decode('" + encoded + "', true);", encoding='utf-8')

    def request(self, method='GET', payload=None, headers=None, raw=None):
        extra = {'Origin': self.origin}
        if method == 'POST':
            extra['Content-Type'] = 'application/json'
        extra.update(headers or {})
        body = raw if raw is not None else (json.dumps(payload).encode() if payload is not None else None)
        req = urllib.request.Request(self.origin + '/api/contact.php', data=body, headers=extra, method=method)
        try:
            response = self.opener.open(req, timeout=20)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            self.assertIn('application/json', response.headers.get('Content-Type', ''))
            self.assertIn('no-store', response.headers.get('Cache-Control', ''))
            return response.status, json.loads(response.read())

    def test_01_unconfigured_never_reports_success(self):
        (self.fixture / 'config/contact.php').unlink()
        self.assertFalse(self.request()[1]['available'])
        code, data = self.request('POST', self.payload)
        self.assertEqual(code, 503)
        self.assertFalse(data['ok'])
        self.assertEqual(self.smtp.messages, [])

    def test_02_csrf_required(self):
        self.payload['csrf'] = 'incorrect'
        self.assertEqual(self.request('POST', self.payload)[0], 403)

    def test_03_foreign_origin_rejected(self):
        self.assertEqual(self.request('POST', self.payload, {'Origin': 'https://foreign.example.test'})[0], 403)

    def test_04_validates_all_fields(self):
        self.payload.update(name='A', email='bad', phone='123', message='curta')
        code, data = self.request('POST', self.payload)
        self.assertEqual(code, 422)
        self.assertEqual(set(data['errors']), {'name', 'email', 'phone', 'message'})

    def test_05_honeypot_rejected(self):
        self.payload['website'] = 'spam.example.test'
        self.assertEqual(self.request('POST', self.payload)[0], 422)

    def test_06_header_injection_rejected(self):
        self.payload['name'] = 'Test\r\nBcc: unwanted@example.test'
        self.assertEqual(self.request('POST', self.payload)[0], 422)

    def test_07_oversized_request_rejected(self):
        self.assertEqual(self.request('POST', raw=b'X' * 20001)[0], 413)

    def test_08_bad_json_and_media_type(self):
        self.assertEqual(self.request('POST', raw=b'{')[0], 400)
        self.assertEqual(self.request('POST', self.payload, {'Content-Type': 'text/plain'})[0], 415)
        self.assertEqual(self.request('POST', payload=[])[0], 400)

    def test_09_method_rejected(self):
        self.assertEqual(self.request('DELETE')[0], 405)

    def test_10_smtp_acceptance_and_utf8(self):
        self.payload['phone'] = ''
        self.payload['name'] = 'João Teste'
        code, data = self.request('POST', self.payload)
        self.assertEqual((code, data.get('ok')), (200, True))
        self.assertEqual(len(self.smtp.messages), 1)
        message = email.message_from_bytes(self.smtp.messages[0], policy=email.policy.default)
        self.assertEqual(message['From'].addresses[0].addr_spec, 'sender@example.test')
        self.assertEqual(message['Reply-To'].addresses[0].addr_spec, 'visitor@example.test')
        self.assertIn('João Teste', message.get_content())
        self.assertIn('Não informado', message.get_content())
        self.assertEqual(self.request('POST', self.payload)[0], 403, 'Token usado não pode enviar duplicado')

    def test_11_smtp_failure_never_reports_success(self):
        self.smtp.reject = True
        code, data = self.request('POST', self.payload)
        self.assertEqual(code, 503)
        self.assertFalse(data['ok'])
        self.assertEqual(len(self.smtp.messages), 0)

    def test_13_sales_contact_without_email_reaches_smtp(self):
        self.payload.pop('email')
        self.payload['profession'] = 'Terapeuta'
        code, data = self.request('POST', self.payload)
        self.assertEqual((code, data.get('ok')), (200, True))
        message = email.message_from_bytes(self.smtp.messages[0], policy=email.policy.default)
        self.assertIsNone(message['Reply-To'])
        self.assertIn('Profissão: Terapeuta', message.get_content())
        self.assertIn('(11) 99999-9999', message.get_content())

    def test_14_sales_contact_requires_whatsapp_and_profession(self):
        self.payload.pop('email')
        self.payload.update(phone='', profession='invalid')
        code, data = self.request('POST', self.payload)
        self.assertEqual(code, 422)
        self.assertEqual(set(data['errors']), {'phone', 'profession'})
        self.assertEqual(self.smtp.messages, [])

    def test_12_rate_limit_and_private_counter(self):
        self.payload['message'] = ''
        for _ in range(5):
            self.assertEqual(self.request('POST', self.payload)[0], 422)
        self.assertEqual(self.request('POST', self.payload)[0], 429)
        raw = (self.fixture / 'var/contact-rate.json').read_text()
        for private in ['127.0.0.1', 'visitor@example.test', 'Pessoa de Teste']:
            self.assertNotIn(private, raw)
        entries = json.loads(raw)
        self.assertEqual(len(entries), 1)
        self.assertEqual(len(next(iter(entries))), 64)


if __name__ == '__main__':
    unittest.main(argv=['integration.py'], verbosity=2)
