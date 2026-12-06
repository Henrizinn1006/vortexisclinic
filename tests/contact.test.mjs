import test from 'node:test';
import assert from 'node:assert/strict';
import { fieldRules } from '../public_html/assets/js/components/contact.js';

test('aceita nomes com acentos e nomes de duas letras', () => {
  assert.equal(fieldRules.name('João da Silva'), '');
  assert.equal(fieldRules.name('Li'), '');
});
test('rejeita nome vazio, excessivo e com injeção de cabeçalho', () => {
  for (const name of ['', 'A', 'a'.repeat(101), 'Teste\r\nBcc: x@y.com']) assert.notEqual(fieldRules.name(name), '');
});
test('aceita e-mail válido com subdomínio e alias', () => {
  assert.equal(fieldRules.email('pessoa+contato@sub.example.com'), '');
});
test('rejeita e-mail malformado e múltiplos destinatários', () => {
  for (const email of ['', 'sem-arroba.com', 'x@dominio', 'x@y.com,z@y.com', 'x@y.com\nBcc:z@y.com']) assert.notEqual(fieldRules.email(email), '');
});
test('telefone é opcional e aceita DDD e número internacional', () => {
  for (const phone of ['', '(11) 99999-9999', '+55 11 99999-9999', '+1 212 555 0123']) assert.equal(fieldRules.phone(phone), '');
});
test('telefone rejeita letras e números fora dos limites', () => {
  for (const phone of ['ligue para mim', '99999', '1'.repeat(16)]) assert.notEqual(fieldRules.phone(phone), '');
});
test('mensagem aceita quebras de linha e respeita limites', () => {
  assert.equal(fieldRules.message('Olá, equipe!\nQuero conhecer a marca.'), '');
  assert.notEqual(fieldRules.message('Olá'), '');
  assert.notEqual(fieldRules.message('a'.repeat(3001)), '');
  assert.equal(fieldRules.message('a'.repeat(3000)), '');
});

test('profissão aceita somente as áreas oferecidas no formulário', () => {
  for (const area of ['Dentista', 'Terapeuta', 'Esteticista', 'Massagista', 'Clínica', 'Outra área', 'Psicologia e terapias', 'Fisioterapia', 'Fonoaudiologia', 'Terapia ocupacional', 'Nutrição', 'Estética', 'Medicina', 'Odontologia', 'Gestão de clínicas', 'Massoterapia']) assert.equal(fieldRules.profession(area), '');
  for (const area of ['', '<script>', 'Outra\nBcc: x@y.com']) assert.notEqual(fieldRules.profession(area), '');
  assert.notEqual(fieldRules.phone('11999999999\n'), '');
});
