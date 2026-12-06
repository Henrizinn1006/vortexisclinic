// Servidor de DESENVOLVIMENTO. A produção usa somente os arquivos e o PHP da Hostinger.
import http from 'node:http';
import { readFile, readdir, stat } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
const root = fileURLToPath(new URL('../public_html/', import.meta.url));
const types = { '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png', '.jpg': 'image/jpeg', '.woff2': 'font/woff2', '.txt': 'text/plain' };

// A prévia estática demonstra as páginas locais. Na hospedagem a API PHP decide a visibilidade.
async function previewSystems() {
  const entries = await readdir(root, { withFileTypes: true });
  const pages = entries.filter(entry => entry.isDirectory() && entry.name.startsWith('vortexis-')).map(entry => entry.name);
  return Promise.all(['sistema-para-terapeutas', ...pages.sort()].map(async folder => {
    const html = await readFile(path.join(root, folder, 'index.html'), 'utf8');
    const therapy = folder === 'sistema-para-terapeutas';
    const slug = therapy ? 'clinic' : folder.slice('vortexis-'.length);
    return {
      slug, name: html.match(/<title>([^|<]+)/i)[1].trim(),
      description: html.match(/<meta name="description" content="([^"]+)"/i)[1],
      status: 'active', landing_url: folder + '/', launch_url: therapy ? 'sistema/' : slug + '/'
    };
  }));
}
const port = Number(process.env.PORT || 4173);
const server = http.createServer(async (request, response) => {
  try {
    const url = new URL(request.url, 'http://localhost');
    const name = decodeURIComponent(url.pathname);
    if (name === '/api/site.php' && request.method === 'GET' && !url.searchParams.has('preview')) {
      const systems = await previewSystems();
      response.writeHead(200, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
      response.end(JSON.stringify({ ok: true, data: { pages: {}, systems, plans: {} } }));
      return;
    }
    const file = path.resolve(root, `.${name.endsWith('/') ? `${name}index.html` : name}`);
    if (!file.startsWith(root) || name.split('/').some(part => part.startsWith('.'))) { response.writeHead(403).end(); return; }
    if (name === '/api/contact.php') {
      response.writeHead(request.method === 'GET' ? 200 : 503, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
      response.end(JSON.stringify({ available: false, csrf: 'static-preview-disabled', ok: false, message: 'O envio requer PHP e configuração SMTP.' })); return;
    }
    if (!['GET', 'HEAD'].includes(request.method) || !types[path.extname(file)]) { response.writeHead(405).end(); return; }
    if (!(await stat(file)).isFile()) throw new Error('not-file');
    response.writeHead(200, { 'Content-Type': types[path.extname(file)], 'Cache-Control': 'no-store' });
    response.end(request.method === 'HEAD' ? undefined : await readFile(file));
  } catch { response.writeHead(404).end('Não encontrado'); }
});
server.listen(port, '127.0.0.1', () => console.log(`Vortexis Clinic — prévia local: http://127.0.0.1:${port}\nCtrl+C para encerrar. O envio real exige PHP + SMTP.`));
server.on('error', error => { console.error(error.message); process.exitCode = 1; });
