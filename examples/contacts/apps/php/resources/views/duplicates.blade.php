<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Acme CRM · Duplicate contacts</title>
<style>
  :root { --ink:#101828; --muted:#667085; --line:#e4e7ec; --bg:#f6f7f9; --php:#7c6cf2; --go:#00add8; --rust:#e0763a; --default:#475467; --ok:#12b76a; --bad:#d92d20; }
  * { box-sizing:border-box; }
  body { margin:0; font:15px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; color:var(--ink); background:var(--bg); }
  .top { background:#fff; border-bottom:1px solid var(--line); padding:14px 36px; display:flex; align-items:center; gap:12px; }
  .logo { width:30px; height:30px; border-radius:8px; background:linear-gradient(135deg,#3d5afe,#7c6cf2); color:#fff; display:grid; place-items:center; font-weight:800; }
  .top b { font-size:16px; } .top span { color:var(--muted); }
  main { max-width:1180px; margin:0 auto; padding:28px 36px 60px; }
  h1 { margin:0; font-size:28px; letter-spacing:-.02em; }
  .sub { color:var(--muted); margin:4px 0 24px; }
  .grid { display:grid; gap:18px; } .g2 { grid-template-columns:minmax(0,1fr) minmax(0,1fr); }
  .grid > * { min-width:0; }
  .scroll { overflow-x:auto; }
  @media (max-width: 1100px) { .g2.stack { grid-template-columns:minmax(0,1fr); } }
  .card { background:#fff; border:1px solid var(--line); border-radius:16px; padding:22px 24px; }
  .card h2 { margin:0 0 4px; font-size:16px; } .card p { margin:0; color:var(--muted); font-size:14px; }
  .action { display:flex; flex-wrap:wrap; gap:14px; }
  .btn { border:0; border-radius:12px; padding:14px 18px; font:700 15px system-ui; color:#fff; cursor:pointer; display:flex; align-items:center; justify-content:space-between; gap:10px; transition:transform .08s, filter .2s; }
  .btn:active { transform:scale(.98); } .btn:hover { filter:brightness(1.07); }
  .btn.php { background:var(--php); } .btn.go { background:var(--go); } .btn.rust { background:var(--rust); } .btn.default { background:var(--default); }
  code { font:13px ui-monospace, SFMono-Regular, Menlo, monospace; background:#f2f4f7; padding:1px 6px; border-radius:6px; }
  .stats { display:flex; gap:28px; margin-top:4px; }
  .stats div b { display:block; font-size:22px; letter-spacing:-.02em; }
  .stats div span { color:var(--muted); font-size:13px; }
  .lanes { display:flex; flex-direction:column; gap:12px; }
  .lane { display:grid; grid-template-columns:90px minmax(0,1fr) 110px; align-items:center; gap:14px; }
  .lane .who { font-weight:700; }
  .bar { height:34px; background:#f2f4f7; border-radius:10px; overflow:hidden; position:relative; }
  .bar i { position:absolute; inset:0 auto 0 0; border-radius:10px; transition:width .25s linear; }
  .bar.running i { background-image:repeating-linear-gradient(45deg, rgba(255,255,255,.25) 0 10px, transparent 10px 20px); background-size:28px 28px; animation:stripes .8s linear infinite; }
  @keyframes stripes { to { background-position:28px 0; } }
  .lane .time { font:700 20px ui-monospace, Menlo, monospace; text-align:right; letter-spacing:-.02em; }
  .lane .time small { display:block; font:500 12px system-ui; color:var(--muted); letter-spacing:0; }
  .speedup { margin-top:14px; font-size:15px; } .speedup b { font-size:26px; letter-spacing:-.02em; }
  table { width:100%; border-collapse:collapse; font-size:14px; }
  th, td { text-align:left; padding:9px 10px; border-bottom:1px solid var(--line); white-space:nowrap; }
  th { color:var(--muted); font-size:12px; text-transform:uppercase; letter-spacing:.05em; }
  td.num { text-align:right; font-variant-numeric:tabular-nums; } th.num { text-align:right; }
  .pill { display:inline-block; padding:2px 10px; border-radius:999px; font-weight:700; font-size:12px; color:#fff; }
  .pill.php { background:var(--php); } .pill.go { background:var(--go); } .pill.rust { background:var(--rust); } .pill.default { background:var(--default); }
  .status { font-weight:600; } .status.queued { color:var(--muted); } .status.running { color:#b54708; } .status.finished { color:var(--ok); } .status.failed { color:var(--bad); }
  .match { display:grid; grid-template-columns:1fr 70px 1fr; gap:10px; align-items:center; padding:10px 0; border-bottom:1px solid var(--line); }
  .match:last-child { border-bottom:0; }
  .person b { display:block; } .person span { color:var(--muted); font-size:13px; }
  .score { text-align:center; font:700 14px ui-monospace, Menlo, monospace; color:var(--ok); }
  .empty { color:var(--muted); font-size:14px; padding:8px 0; }
  .clear { background:none; border:1px solid var(--line); border-radius:8px; padding:6px 12px; color:var(--muted); cursor:pointer; font:600 13px system-ui; }
  .row { display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap; margin-bottom:10px; }
</style>
</head>
<body>
<div class="top"><div class="logo">A</div><b>Acme CRM</b><span>· Contacts · Duplicates</span></div>
<main>
  <h1>Duplicate contacts</h1>
  <p class="sub">Every contact is compared with every other contact that starts with the same letter, using Jaro-Winkler similarity on the name. Pairs scoring {{ $threshold }} or more are likely duplicates.</p>

  <div class="card action">
    @foreach (['php' => 'PHP', 'go' => 'Go', 'rust' => 'Rust'] as $engine => $label)
      <form method="post" action="/duplicates">
        @csrf
        <button class="btn {{ $engine }}" name="engine" value="{{ $engine }}">Find duplicates in {{ $label }}</button>
      </form>
    @endforeach
  </div>

  <div class="grid" style="margin-top:18px">
    <div class="card">
      <div class="row"><h2>Latest runs</h2><div class="stats"><div><b>{{ number_format($contacts) }}</b><span>contacts</span></div><div><b id="pairs">–</b><span>pairs compared per run</span></div></div></div>
      <div class="lanes" id="lanes"><div class="empty">Start a search to see it here.</div></div>
      <div class="speedup" id="speedup"></div>
    </div>

    <div class="grid g2 stack">
      <div class="card">
        <h2>Fuzzy matches found</h2>
        <p id="sample-title">A sample of the pairs the latest search found that are not exact matches.</p>
        <div id="samples" style="margin-top:10px"><div class="empty">No finished search yet.</div></div>
      </div>
      <div class="card">
        <div class="row"><h2>History</h2><button class="clear" id="clear">Clear runs</button></div>
        <div class="scroll"><table>
          <thead><tr><th>#</th><th>Ran in</th><th>Status</th><th class="num">Matching</th><th class="num">Total</th><th class="num">Duplicates</th><th class="num">Checksum</th></tr></thead>
          <tbody id="history"><tr><td colspan="7" class="empty">No runs yet.</td></tr></tbody>
        </table></div>
      </div>
    </div>
  </div>
</main>

<script>
const csrf = document.querySelector('meta[name=csrf-token]').content;
const names = { php: 'PHP', go: 'Go', rust: 'Rust', default: 'Default' };
let state = { runs: [], samples: [] }, offset = 0;

const post = (url, body = {}) => fetch(url, { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(body) });
document.getElementById('clear').addEventListener('click', () => post('/duplicates/clear').then(poll));

const fmt = n => n == null ? '–' : Number(n).toLocaleString('en-US');
const secs = ms => ms == null ? '–' : (ms / 1000).toFixed(ms < 10000 ? 2 : 1) + 's';
const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

// While a run is active, its clock is the time since it was queued.
function elapsed(run) {
  if (run.status === 'finished' || run.status === 'failed') return run.finished_at - run.queued_at;
  return Date.now() + offset - run.queued_at;
}

function render() {
  const runs = state.runs;
  // One lane per engine: its newest run.
  const lanes = [];
  for (const run of runs) if (!lanes.find(l => l.engine === run.engine)) lanes.push(run);
  lanes.sort((a, b) => ['php', 'go', 'rust'].indexOf(a.engine) - ['php', 'go', 'rust'].indexOf(b.engine));

  const max = Math.max(5000, ...lanes.map(elapsed));
  document.getElementById('lanes').innerHTML = lanes.length === 0 ? '<div class="empty">Start a search to see it here.</div>' : lanes.map(run => {
    const ms = elapsed(run), active = run.status === 'queued' || run.status === 'running';
    const label = run.status === 'finished' ? `matching ${secs(run.compute_ms)}` : run.status === 'failed' ? 'failed' : run.status + '…';
    return `<div class="lane"><div class="who"><span class="pill ${run.engine}">${names[run.engine]}</span></div>
      <div class="bar ${active ? 'running' : ''}"><i style="width:${Math.max(1.5, ms / max * 100)}%; background-color:var(--${run.engine})"></i></div>
      <div class="time">${secs(ms)}<small>${label}</small></div></div>`;
  }).join('');

  // Compare PHP with the newest finished Go or Rust run.
  const php = lanes.find(l => l.engine === 'php' && l.status === 'finished');
  const fast = lanes.filter(l => l.engine !== 'php' && l.status === 'finished').sort((a, b) => b.id - a.id)[0];
  document.getElementById('speedup').innerHTML = php && fast
    ? `<b>${(php.compute_ms / fast.compute_ms).toFixed(0)}× faster</b> matching in ${names[fast.engine]} than in PHP (${secs(php.compute_ms)} → ${secs(fast.compute_ms)}), with ${php.checksum === fast.checksum ? 'matching checksums ✓' : 'different checksums ✗'}`
    : '';

  const compared = runs.find(r => r.compared);
  document.getElementById('pairs').textContent = compared ? fmt(compared.compared) : '–';

  document.getElementById('history').innerHTML = runs.length === 0 ? '<tr><td colspan="7" class="empty">No runs yet.</td></tr>' : runs.map(run => `<tr>
    <td>${run.id}</td><td><span class="pill ${run.engine}">${names[run.engine]}</span></td>
    <td class="status ${run.status}" title="${esc(run.error)}">${run.status}</td>
    <td class="num">${secs(run.compute_ms)}</td><td class="num">${run.status === 'finished' ? secs(run.finished_at - run.queued_at) : secs(elapsed(run))}</td>
    <td class="num">${fmt(run.duplicates)}</td><td class="num"><code>${run.checksum ?? '–'}</code></td></tr>`).join('');

  const latest = runs.find(r => r.id === state.latest);
  document.getElementById('sample-title').textContent = latest ? `Fuzzy matches from run #${latest.id} (${names[latest.engine]}): pairs that aren't exact matches.` : 'A sample of the pairs the latest search found that are not exact matches.';
  document.getElementById('samples').innerHTML = state.samples.length === 0 ? '<div class="empty">No finished search yet.</div>' : state.samples.map(s => `<div class="match">
    <div class="person"><b>${esc(s.a_first)} ${esc(s.a_last)}</b><span>#${s.a_id} · ${esc(s.a_email)}</span></div>
    <div class="score">${Number(s.score).toFixed(3)}</div>
    <div class="person"><b>${esc(s.b_first)} ${esc(s.b_last)}</b><span>#${s.b_id} · ${esc(s.b_email)}</span></div></div>`).join('');
}

async function poll() {
  const response = await fetch('/duplicates/state', { headers: { Accept: 'application/json' } });
  state = await response.json();
  offset = state.now - Date.now();
  render();
}

poll();
setInterval(poll, 1000);
setInterval(render, 100);
</script>
</body>
</html>
