// Captura somente leitura: entra em cada conta, abre as telas do menu, tira print em 1280 e 360 e mede indicadores.
// A senha é lida do .env e nunca é impressa nem gravada.
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
const P = fileURLToPath(new URL('..', import.meta.url)).replace(/[\/]$/, ''); // a pasta do projeto, em qualquer máquina
const OUT = `${P}/REVISÃO-final-FRONT/prints`;
mkdirSync(OUT, { recursive: true });
const env = readFileSync(`${P}/.env`, 'utf8');
const SENHA = (env.match(/^DEMO_SENHA=(.*)$/m)?.[1] ?? '').trim().replace(/^['"]|['"]$/g, '');
const BASE = 'http://127.0.0.1:8000';
const S = process.argv[2];
const edge = spawn('C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe', ['--headless=new', '--remote-debugging-port=9334', `--user-data-dir=${S}/perfil-rev`, '--no-first-run', 'about:blank'], { stdio: 'ignore' });
const espera = (ms) => new Promise((r) => setTimeout(r, ms));
let alvo;
for (let i = 0; i < 60 && !alvo; i++) { await espera(200); try { alvo = (await (await fetch('http://127.0.0.1:9334/json/list')).json()).find((t) => t.type === 'page'); } catch {} }
const ws = new WebSocket(alvo.webSocketDebuggerUrl);
await new Promise((r) => { ws.onopen = r; });
let seq = 0; const pend = new Map(); let erros = [];
ws.onmessage = (m) => { const d = JSON.parse(m.data); if (d.id) { pend.get(d.id)?.(d.result); pend.delete(d.id); } else if (d.method === 'Runtime.exceptionThrown') erros.push(d.params.exceptionDetails.exception?.description?.slice(0, 160) ?? d.params.exceptionDetails.text); };
const cdp = (method, params = {}) => new Promise((r) => { const id = ++seq; pend.set(id, r); ws.send(JSON.stringify({ id, method, params })); });
await cdp('Runtime.enable'); await cdp('Page.enable'); await cdp('Network.enable');
const js = async (e) => (await cdp('Runtime.evaluate', { expression: e, returnByValue: true, awaitPromise: true })).result?.value;
const tela = (width, height) => cdp('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 500 });
const ir = async (url) => { await cdp('Page.navigate', { url }); await espera(1800); };
const foto = async (nome) => {
    const h = Math.min(3200, await js('Math.max(document.documentElement.scrollHeight, innerHeight)'));
    const w = await js('innerWidth');
    const r = await cdp('Page.captureScreenshot', { clip: { x: 0, y: 0, width: w, height: h, scale: 1 }, captureBeyondViewport: true });
    writeFileSync(`${OUT}/${nome}.png`, Buffer.from(r.data, 'base64'));
};
const MEDIR = `(() => {
  const vis = (e) => { const r = e.getBoundingClientRect(); const s = getComputedStyle(e); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'; };
  const alvos = [...document.querySelectorAll('a,button,select,input:not([type=hidden]),[role=button]')].filter(vis);
  const pequenos = alvos.filter((e) => { const r = e.getBoundingClientRect(); return r.height < 44 && !(e.tagName === 'INPUT' && ['checkbox','radio'].includes(e.type)); }).map((e) => (e.innerText || e.getAttribute('aria-label') || e.name || e.tagName).trim().slice(0, 30) + ' ' + Math.round(e.getBoundingClientRect().height) + 'px');
  const semRotulo = [...document.querySelectorAll('input:not([type=hidden]),select,textarea')].filter(vis).filter((e) => !(e.labels?.length) && !e.getAttribute('aria-label') && !e.getAttribute('aria-labelledby')).map((e) => e.name || e.placeholder || e.type);
  const textos = [...document.querySelectorAll('body *')].filter((e) => e.childElementCount === 0 && e.textContent.trim() && vis(e));
  const miudos = textos.filter((e) => parseFloat(getComputedStyle(e).fontSize) < 14).map((e) => e.textContent.trim().slice(0, 25) + ' ' + getComputedStyle(e).fontSize);
  const cortados = textos.filter((e) => e.scrollWidth > e.clientWidth + 2 && getComputedStyle(e).overflow !== 'visible').map((e) => e.textContent.trim().slice(0, 30));
  const largos = [...document.querySelectorAll('body *')].filter(vis).filter((e) => e.getBoundingClientRect().right > innerWidth + 2 && !e.closest('[style*=overflow],.tabela-rolagem,.table-wrap')).slice(0, 5).map((e) => e.tagName + '.' + (e.className?.toString?.() || '').split(' ')[0]);
  const h = [...document.querySelectorAll('h1,h2')].filter(vis).map((e) => e.tagName + ': ' + e.innerText.trim().slice(0, 50));
  const botoes = alvos.filter((e) => e.tagName === 'BUTTON').map((e) => (e.innerText || e.getAttribute('aria-label') || '').trim().replace(/\\s+/g, ' ').slice(0, 30)).filter(Boolean);
  return { titulo: document.title, url: location.pathname + location.search, rolagemHorizontal: document.documentElement.scrollWidth > innerWidth + 1, larguraDoc: document.documentElement.scrollWidth, altura: document.documentElement.scrollHeight, cabecalhos: h, botoes: [...new Set(botoes)].slice(0, 40), pequenos: pequenos.slice(0, 25), nPequenos: pequenos.length, semRotulo, miudos: miudos.slice(0, 15), nMiudos: miudos.length, cortados: cortados.slice(0, 10), largos };
})()`;
const relatorio = {};
const capturar = async (conta, rota, rotulo) => {
    for (const [w, hh] of [[1280, 800], [360, 740]]) {
        erros = [];
        await tela(w, hh); await ir(BASE + rota);
        const m = await js(MEDIR); m.erros = erros;
        const nome = `${conta}__${rotulo}__${w}`;
        relatorio[nome] = m; await foto(nome);
        console.log(nome, m?.url, m?.rolagemHorizontal ? 'ROLAGEM-H' : '', 'peq', m?.nPequenos, 'miudos', m?.nMiudos, erros.length ? 'ERROS ' + erros.length : '');
    }
};
// Sem login
await tela(1280, 800);
await cdp('Network.clearBrowserCookies');
if (!process.env.SEMANON) { await capturar('anonimo', '/login', 'login');
await capturar('anonimo', '/', 'vitrine');
await capturar('anonimo', '/rota-que-nao-existe', 'erro404'); }
const contas = process.argv.slice(3);
const extras = { vet1: [['/painel', 'painel'], ['/pets/5', 'pet'], ['/tutores/1', 'tutor'], ['/prontuarios/1', 'prontuario'], ['/vendas/nova', 'nova-venda'], ['/perfil', 'perfil']], vet2: [['/pets/5', 'pet'], ['/prontuarios/1', 'prontuario'], ['/perfil', 'perfil']], recepcao1: [['/pets/5', 'pet'], ['/tutores/1', 'tutor']], estetica1: [['/vendas/nova', 'nova-venda']], vendas1: [['/vendas/nova', 'nova-venda']], administracao: [['/perfil', 'perfil']] };
for (const conta of contas) {
    await cdp('Network.clearBrowserCookies');
    await tela(1280, 800); await ir(BASE + '/login');
    await js(`document.getElementById('email').value = ${JSON.stringify(conta + '@clinica.sentinel.br')}; document.getElementById('password').value = ${JSON.stringify(SENHA)}; document.getElementById('login-form').requestSubmit();`);
    await espera(2500);
    const onde = await js('location.pathname');
    if (onde === '/login' || /senha/.test(onde)) { console.log('PAROU', conta, 'ficou em', onde); relatorio[conta + '__login'] = { parou: onde }; continue; }
    const menu = await js(`(() => { try { return JSON.parse(document.querySelector('script[data-page]')?.textContent || document.querySelector('[data-page]')?.dataset.page || '{}').props?.menu?.map((m) => m.caminho) ?? []; } catch { return []; } })()`) ?? [];
    relatorio[conta + '__menu'] = { inicio: onde, menu };
    console.log(conta, 'inicio', onde, 'menu', menu.join(','));
    if (!process.env.SOEXTRAS) for (const c of menu) await capturar(conta, '/' + c, c);
    if (!process.env.SEMEXTRAS) for (const [rota, rotulo] of extras[conta] ?? []) await capturar(conta, rota, rotulo);
}
writeFileSync(`${S}/metricas-${process.env.SEMANON ? 2 : 1}.json`, JSON.stringify(relatorio, null, 1));
edge.kill(); ws.close(); process.exit(0);
