<?php
/**
 * HostPanel - Webes vezérlőpanel
 * Apache virtuális host kezelő + Cloudflare Tunnel integráció
 */

session_start();

define('API_URL', 'http://127.0.0.1:5000');
define('API_KEY_FILE', '/var/hostpanel/api.key');

// ── API kulcs betöltése ──────────────────────────────────────────────────
function get_api_key() {
    if (file_exists(API_KEY_FILE)) {
        return trim(file_get_contents(API_KEY_FILE));
    }
    $ctx = stream_context_create(['http' => ['timeout' => 3]]);
    $resp = @file_get_contents(API_URL . '/api/key-info', false, $ctx);
    if ($resp) {
        $data = json_decode($resp, true);
        return $data['api_key'] ?? '';
    }
    return '';
}

$API_KEY = get_api_key();

// ── API hívás ────────────────────────────────────────────────────────────
function api($method, $path, $data = null) {
    global $API_KEY;
    $url  = API_URL . $path;
    $opts = [
        'http' => [
            'method'        => $method,
            'header'        => "Content-Type: application/json\r\nX-API-Key: $API_KEY\r\n",
            'timeout'       => 15,
            'ignore_errors' => true,
        ]
    ];
    if ($data !== null) {
        $opts['http']['content'] = json_encode($data);
    }
    $ctx  = stream_context_create($opts);
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) {
        return ['error' => 'API nem elérhető'];
    }
    return json_decode($resp, true) ?? ['error' => 'Érvénytelen API válasz'];
}

// ── POST akciók ──────────────────────────────────────────────────────────
$message  = null;
$msg_type = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $name   = trim($_POST['name'] ?? '');
        $domain = trim($_POST['domain'] ?? '');
        if ($name === '') {
            $message = 'Szerver neve kötelező!';
            $msg_type = 'error';
        } else {
            $result = api('POST', '/api/servers', ['name' => $name, 'domain' => $domain]);
            if (isset($result['error'])) {
                $message  = 'Hiba: ' . $result['error'];
                $msg_type = 'error';
            } else {
                $srv      = $result['server'];
                $message  = "✅ Szerver '<b>{$srv['name']}</b>' létrehozva! Port: {$srv['port']}, phpMyAdmin: {$srv['pma_port']}";
                if (!empty($result['warnings'])) {
                    $message .= '<br>⚠️ ' . implode(', ', $result['warnings']);
                }
            }
        }
    }

    elseif ($action === 'start') {
        $name   = $_POST['server_name'] ?? '';
        $result = api('POST', "/api/servers/$name/start");
        $message = isset($result['error']) ? '❌ ' . $result['error'] : "▶️ '$name' elindítva";
        if (isset($result['error'])) $msg_type = 'error';
    }

    elseif ($action === 'stop') {
        $name   = $_POST['server_name'] ?? '';
        $result = api('POST', "/api/servers/$name/stop");
        $message = isset($result['error']) ? '❌ ' . $result['error'] : "⏹️ '$name' leállítva";
        if (isset($result['error'])) $msg_type = 'error';
    }

    elseif ($action === 'set_domain') {
        $name   = $_POST['server_name'] ?? '';
        $domain = trim($_POST['domain'] ?? '');
        $result = api('PUT', "/api/servers/$name/domain", ['domain' => $domain]);
        $message = isset($result['error']) ? '❌ ' . $result['error'] : "🌐 Domain beállítva: $domain";
        if (isset($result['error'])) $msg_type = 'error';
    }

    elseif ($action === 'delete') {
        $name   = $_POST['server_name'] ?? '';
        $result = api('DELETE', "/api/servers/$name");
        $message = isset($result['error']) ? '❌ ' . $result['error'] : "🗑️ '$name' törölve";
        if (isset($result['error'])) $msg_type = 'error';
    }

    elseif ($action === 'cf_save') {
        $body = [];
        if (!empty($_POST['api_token']))  $body['api_token']  = trim($_POST['api_token']);
        if (!empty($_POST['account_id'])) $body['account_id'] = trim($_POST['account_id']);
        if (!empty($_POST['zone_id']))    $body['zone_id']    = trim($_POST['zone_id']);
        if (!empty($_POST['base_domain']))$body['base_domain']= trim($_POST['base_domain']);
        $result  = api('POST', '/api/cloudflare/config', $body);
        $message  = isset($result['error']) ? '❌ ' . $result['error'] : '☁️ Cloudflare beállítások mentve!';
        if (isset($result['error'])) $msg_type = 'error';
    }

    elseif ($action === 'tunnel_create') {
        $name      = $_POST['server_name'] ?? '';
        $subdomain = trim($_POST['subdomain'] ?? $name);
        $result    = api('POST', "/api/servers/$name/tunnel", ['subdomain' => $subdomain]);
        if (isset($result['error'])) {
            $message  = '❌ Tunnel hiba: ' . $result['error'];
            $msg_type = 'error';
        } else {
            $message = "☁️ Tunnel létrehozva! Domain: <b>{$result['domain']}</b>";
            if (!empty($result['warnings'])) {
                $message .= '<br>⚠️ ' . implode(', ', $result['warnings']);
            }
        }
    }

    elseif ($action === 'tunnel_delete') {
        $name   = $_POST['server_name'] ?? '';
        $result = api('DELETE', "/api/servers/$name/tunnel");
        $message = isset($result['error']) ? '❌ ' . $result['error'] : "☁️ Tunnel törölve: $name";
        if (isset($result['error'])) $msg_type = 'error';
    }
}

// ── Adatok lekérése ──────────────────────────────────────────────────────
$servers_data = api('GET', '/api/servers');
$servers      = is_array($servers_data) && !isset($servers_data['error']) ? $servers_data : [];
$api_ok       = !isset($servers_data['error']);

$cf_cfg       = api('GET', '/api/cloudflare/config');
$cf_ok        = !isset($cf_cfg['error']) && ($cf_cfg['api_token_set'] ?? false);

$total   = count($servers);
$running = count(array_filter($servers, fn($s) => $s['status'] === 'running'));
$stopped = $total - $running;
$tunnels = count(array_filter($servers, fn($s) => !empty($s['cf_tunnel_id'])));
?>
<!DOCTYPE html>
<html lang="hu">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>HostPanel – Vezérlőpult</title>
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;700&family=Outfit:wght@300;400;500;600;700;900&display=swap" rel="stylesheet">
<style>
:root {
  --bg:      #0a0e1a;
  --bg2:     #0f1525;
  --bg3:     #151d33;
  --border:  #1e2d50;
  --accent:  #3b82f6;
  --accent2: #60a5fa;
  --green:   #22c55e;
  --red:     #ef4444;
  --yellow:  #f59e0b;
  --cf:      #f6821f;
  --text:    #e2e8f0;
  --text2:   #94a3b8;
  --text3:   #64748b;
  --radius:  12px;
  --shadow:  0 4px 24px rgba(0,0,0,0.4);
}

* { box-sizing: border-box; margin: 0; padding: 0; }

body {
  font-family: 'Outfit', sans-serif;
  background: var(--bg);
  color: var(--text);
  min-height: 100vh;
  background-image: radial-gradient(ellipse 80% 50% at 50% -20%, rgba(59,130,246,0.15) 0%, transparent 60%);
}

/* ── Header ── */
.header {
  background: var(--bg2);
  border-bottom: 1px solid var(--border);
  padding: 0 40px;
  display: flex; align-items: center; justify-content: space-between;
  height: 64px; position: sticky; top: 0; z-index: 100;
  backdrop-filter: blur(10px);
}

.logo {
  font-size: 1.4rem; font-weight: 900; letter-spacing: -0.5px;
  background: linear-gradient(135deg, #3b82f6 0%, #60a5fa 50%, #93c5fd 100%);
  -webkit-background-clip: text; -webkit-text-fill-color: transparent;
}
.logo span { color: var(--text2); -webkit-text-fill-color: var(--text2); font-weight: 300; font-size: 0.9rem; margin-left: 8px; }

.header-right { display: flex; align-items: center; gap: 12px; }

.status-badge {
  display: flex; align-items: center; gap: 8px;
  font-size: 0.8rem; color: var(--text2);
  background: var(--bg3); border: 1px solid var(--border);
  padding: 6px 14px; border-radius: 20px;
}
.status-dot { width: 8px; height: 8px; border-radius: 50%; animation: pulse 2s infinite; }
.status-dot.ok  { background: var(--green); box-shadow: 0 0 8px var(--green); }
.status-dot.err { background: var(--red); animation: none; }
.status-dot.cf  { background: var(--cf); box-shadow: 0 0 8px var(--cf); }

/* ── Tabs ── */
.nav-tabs {
  display: flex; gap: 4px;
  background: var(--bg3); border: 1px solid var(--border);
  border-radius: 10px; padding: 4px;
}
.nav-tab {
  padding: 6px 16px; border-radius: 7px; cursor: pointer;
  font-family: 'Outfit', sans-serif; font-size: 0.85rem; font-weight: 500;
  color: var(--text2); transition: all 0.15s; border: none; background: none;
}
.nav-tab:hover { color: var(--text); }
.nav-tab.active { background: var(--bg2); color: var(--text); box-shadow: 0 2px 8px rgba(0,0,0,0.3); }

@keyframes pulse { 0%,100% { opacity:1; } 50% { opacity:0.4; } }
@keyframes slideIn { from { opacity:0; transform:translateY(-8px); } to { opacity:1; transform:translateY(0); } }

/* ── Layout ── */
.container { max-width: 1200px; margin: 0 auto; padding: 32px 20px; }
.tab-content { display: none; }
.tab-content.active { display: block; }

/* ── Message ── */
.msg {
  padding: 14px 20px; border-radius: var(--radius);
  margin-bottom: 24px; font-size: 0.95rem;
  border-left: 4px solid; animation: slideIn 0.3s ease;
}
.msg.success { background: rgba(34,197,94,0.1);  border-color: var(--green); color: #86efac; }
.msg.error   { background: rgba(239,68,68,0.1);   border-color: var(--red);   color: #fca5a5; }

/* ── Stats ── */
.stats { display: grid; grid-template-columns: repeat(5,1fr); gap: 16px; margin-bottom: 32px; }
.stat-card {
  background: var(--bg2); border: 1px solid var(--border);
  border-radius: var(--radius); padding: 20px 24px;
  display: flex; flex-direction: column; gap: 4px;
}
.stat-card .val { font-size: 2rem; font-weight: 700; color: var(--accent2); font-family: 'JetBrains Mono', monospace; }
.stat-card .lbl { font-size: 0.8rem; color: var(--text3); text-transform: uppercase; letter-spacing: 0.05em; }

/* ── Create panel ── */
.create-panel {
  background: var(--bg2); border: 1px solid var(--border);
  border-radius: var(--radius); padding: 28px 32px;
  margin-bottom: 32px; box-shadow: var(--shadow);
}
.create-panel h2 { font-size: 1.1rem; font-weight: 600; margin-bottom: 20px; color: var(--text2); }
.create-panel h2 span { color: var(--accent2); }

.form-row { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
.form-group { display: flex; flex-direction: column; gap: 6px; }
.form-group label { font-size: 0.8rem; color: var(--text3); text-transform: uppercase; letter-spacing: 0.05em; }

input[type="text"], input[type="password"] {
  background: var(--bg3); border: 1px solid var(--border);
  border-radius: 8px; color: var(--text);
  font-family: 'JetBrains Mono', monospace; font-size: 0.95rem;
  padding: 10px 16px; outline: none; transition: border-color 0.2s;
  min-width: 220px;
}
input[type="text"]:focus, input[type="password"]:focus { border-color: var(--accent); }
input[type="text"]::placeholder, input[type="password"]::placeholder { color: var(--text3); }

/* ── Buttons ── */
.btn {
  display: inline-flex; align-items: center; gap: 8px;
  border: none; border-radius: 8px;
  font-family: 'Outfit', sans-serif; font-weight: 600; font-size: 0.9rem;
  padding: 10px 20px; cursor: pointer; transition: all 0.2s;
  text-decoration: none; white-space: nowrap;
}
.btn-primary { background: linear-gradient(135deg,#2563eb,#3b82f6); color: white; box-shadow: 0 4px 15px rgba(59,130,246,0.3); }
.btn-primary:hover { transform: translateY(-1px); box-shadow: 0 6px 20px rgba(59,130,246,0.4); }
.btn-success { background: rgba(34,197,94,0.15); color: var(--green); border: 1px solid rgba(34,197,94,0.3); }
.btn-success:hover { background: rgba(34,197,94,0.25); }
.btn-danger  { background: rgba(239,68,68,0.15);  color: var(--red);   border: 1px solid rgba(239,68,68,0.3); }
.btn-danger:hover  { background: rgba(239,68,68,0.25); }
.btn-ghost   { background: var(--bg3); color: var(--text2); border: 1px solid var(--border); }
.btn-ghost:hover   { border-color: var(--accent); color: var(--accent2); }
.btn-cf      { background: rgba(246,130,31,0.15); color: var(--cf); border: 1px solid rgba(246,130,31,0.3); }
.btn-cf:hover      { background: rgba(246,130,31,0.25); }
.btn-sm { padding: 6px 12px; font-size: 0.8rem; }

/* ── Server cards ── */
.servers-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; }
.servers-header h2 { font-size: 1.1rem; font-weight: 600; color: var(--text2); }
.server-grid { display: flex; flex-direction: column; gap: 16px; }

.server-card {
  background: var(--bg2); border: 1px solid var(--border);
  border-radius: var(--radius); overflow: hidden;
  transition: border-color 0.2s, box-shadow 0.2s; box-shadow: var(--shadow);
}
.server-card:hover { border-color: rgba(59,130,246,0.4); }
.server-card.running { border-left: 3px solid var(--green); }
.server-card.stopped { border-left: 3px solid var(--text3); }

.card-header {
  display: flex; align-items: center; justify-content: space-between;
  padding: 18px 24px; cursor: pointer;
}
.card-title { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }

.srv-status { width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0; }
.srv-status.running { background: var(--green); box-shadow: 0 0 8px var(--green); animation: pulse 2s infinite; }
.srv-status.stopped { background: var(--text3); }

.srv-name   { font-size: 1.05rem; font-weight: 700; font-family: 'JetBrains Mono', monospace; }
.srv-domain { font-size: 0.8rem; color: var(--text3); }

.cf-pill {
  display: inline-flex; align-items: center; gap: 5px;
  background: rgba(246,130,31,0.1); border: 1px solid rgba(246,130,31,0.25);
  color: var(--cf); font-size: 0.75rem; padding: 2px 8px; border-radius: 20px;
}

.toggle-icon { color: var(--text3); font-size: 1.2rem; transition: transform 0.3s; }
.server-card.expanded .toggle-icon { transform: rotate(180deg); }

.card-body { display: none; padding: 20px 24px; border-top: 1px solid var(--border); }
.server-card.expanded .card-body { display: block; }

.info-grid {
  display: grid; grid-template-columns: repeat(3,1fr);
  gap: 16px; margin-bottom: 20px;
}
.info-item .key { font-size: 0.75rem; color: var(--text3); text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 4px; }
.info-item .val {
  font-family: 'JetBrains Mono', monospace; font-size: 0.9rem; color: var(--text);
  background: var(--bg3); padding: 6px 10px; border-radius: 6px;
  border: 1px solid var(--border); display: flex; align-items: center; gap: 6px;
}
.info-item .val.green { color: var(--green); }
.info-item .val.gray  { color: var(--text3); }

.copy-btn {
  cursor: pointer; color: var(--text3); font-size: 0.75rem;
  margin-left: auto; background: none; border: none; padding: 2px 4px; border-radius: 4px;
}
.copy-btn:hover { color: var(--accent2); background: rgba(59,130,246,0.1); }

.port-link {
  display: inline-flex; align-items: center; gap: 4px;
  color: var(--accent2); text-decoration: none; font-size: 0.8rem;
  background: rgba(59,130,246,0.1); padding: 3px 8px; border-radius: 4px;
}
.port-link:hover { background: rgba(59,130,246,0.2); }

.actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-bottom: 16px; }

/* ── Domain form ── */
.domain-form {
  display: flex; gap: 8px; align-items: center;
  background: var(--bg3); border: 1px solid var(--border);
  border-radius: 8px; padding: 6px 8px; margin-top: 12px;
}
.domain-form input { min-width: 200px; border: none; background: transparent; padding: 4px 8px; }
.domain-form input:focus { border-color: transparent; }

/* ── Tunnel section ── */
.tunnel-box {
  background: var(--bg3); border: 1px solid var(--border);
  border-radius: 10px; padding: 16px 20px; margin-top: 16px;
}
.tunnel-box-header {
  display: flex; align-items: center; justify-content: space-between;
  margin-bottom: 12px;
}
.tunnel-box-title { font-size: 0.9rem; font-weight: 600; color: var(--cf); display: flex; align-items: center; gap: 6px; }
.tunnel-meta { display: flex; gap: 16px; flex-wrap: wrap; }
.tunnel-meta-item { font-size: 0.8rem; color: var(--text2); }
.tunnel-meta-item code { color: var(--cf); font-family: 'JetBrains Mono', monospace; font-size: 0.8rem; }

.tunnel-create-form {
  display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap;
}
.tunnel-domain-preview {
  font-size: 0.8rem; color: var(--text3); margin-top: 4px;
}

/* ── CF Settings panel ── */
.cf-panel {
  background: var(--bg2); border: 1px solid var(--border);
  border-radius: var(--radius); padding: 28px 32px;
  margin-bottom: 28px; box-shadow: var(--shadow);
}
.cf-panel h2 { font-size: 1.1rem; font-weight: 600; margin-bottom: 6px; display: flex; align-items: center; gap: 8px; }
.cf-panel .subtitle { font-size: 0.85rem; color: var(--text3); margin-bottom: 24px; }
.cf-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 20px; }
.cf-form-group { display: flex; flex-direction: column; gap: 6px; }
.cf-form-group label { font-size: 0.8rem; color: var(--text3); text-transform: uppercase; letter-spacing: 0.05em; }
.cf-form-group .hint { font-size: 0.75rem; color: var(--text3); margin-top: 3px; }
.cf-form-group input { min-width: auto; width: 100%; }

.install-box {
  background: var(--bg3); border: 1px solid var(--border);
  border-radius: 10px; padding: 20px 24px;
}
.install-box h3 { font-size: 0.9rem; color: var(--text2); margin-bottom: 12px; }
.install-box pre {
  background: var(--bg); border: 1px solid var(--border); border-radius: 8px;
  padding: 14px; font-size: 0.8rem; color: var(--green);
  overflow-x: auto; line-height: 1.8; font-family: 'JetBrains Mono', monospace;
}

/* ── Alert ── */
.alert {
  padding: 12px 16px; border-radius: 8px; font-size: 0.85rem;
  display: flex; align-items: flex-start; gap: 8px; margin-bottom: 16px;
}
.alert-info { background: rgba(59,130,246,0.08); border: 1px solid rgba(59,130,246,0.2); color: #93c5fd; }
.alert-warn { background: rgba(245,158,11,0.08); border: 1px solid rgba(245,158,11,0.2); color: #fcd34d; }

/* ── Empty ── */
.empty { text-align: center; padding: 60px 20px; color: var(--text3); }
.empty .icon { font-size: 3rem; margin-bottom: 12px; }
.empty p { font-size: 1.05rem; margin-bottom: 6px; color: var(--text2); }

/* ── Dialog ── */
.overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.7); z-index: 200; backdrop-filter: blur(4px); align-items: center; justify-content: center; }
.overlay.active { display: flex; }
.dialog { background: var(--bg2); border: 1px solid var(--border); border-radius: var(--radius); padding: 32px; max-width: 460px; width: 90%; box-shadow: var(--shadow); }
.dialog h3 { font-size: 1.1rem; margin-bottom: 10px; }
.dialog p  { color: var(--text2); font-size: 0.9rem; margin-bottom: 16px; }
.dialog-actions { display: flex; gap: 10px; justify-content: flex-end; margin-top: 20px; }
.dialog-form-group { margin-bottom: 14px; }
.dialog-form-group label { display: block; font-size: 0.8rem; color: var(--text3); text-transform: uppercase; margin-bottom: 5px; }
.dialog-form-group input { width: 100%; min-width: auto; }
.dialog-hint { font-size: 0.75rem; color: var(--text3); margin-top: 4px; }

/* ── Responsive ── */
@media (max-width: 768px) {
  .header { padding: 0 16px; }
  .stats  { grid-template-columns: repeat(2,1fr); }
  .info-grid { grid-template-columns: 1fr 1fr; }
  .form-row { flex-direction: column; }
  input[type="text"], input[type="password"] { min-width: 100%; }
  .cf-grid { grid-template-columns: 1fr; }
  .nav-tabs { display: none; }
}
</style>
</head>
<body>

<!-- ── Header ── -->
<header class="header">
  <div class="logo">HostPanel <span>Apache Manager</span></div>
  <div class="header-right">
    <div class="nav-tabs">
      <button class="nav-tab active" onclick="switchTab('servers')">⚡ Szerverek</button>
      <button class="nav-tab" onclick="switchTab('cloudflare')">☁️ Cloudflare</button>
    </div>
    <div class="status-badge">
      <span class="status-dot <?= $api_ok ? 'ok' : 'err' ?>"></span>
      <?= $api_ok ? 'API Online' : 'API Offline' ?>
    </div>
    <?php if ($cf_ok): ?>
    <div class="status-badge">
      <span class="status-dot cf"></span>
      CF Aktív
    </div>
    <?php endif; ?>
  </div>
</header>

<div class="container">

  <!-- ── Üzenet ── -->
  <?php if ($message): ?>
  <div class="msg <?= $msg_type ?>"><?= $message ?></div>
  <?php endif; ?>

  <?php if (!$api_ok): ?>
  <div class="msg error">
    ⚠️ A Python backend nem elérhető! Indítsa el: <code>python3 /var/hostpanel/backend/app.py</code>
  </div>
  <?php endif; ?>

  <?php if (!$cf_ok): ?>
  <div class="alert alert-warn">
    ☁️ A Cloudflare nincs beállítva.
    <a href="#" onclick="switchTab('cloudflare')" style="color:inherit;font-weight:600;margin-left:4px">Beállítás →</a>
  </div>
  <?php endif; ?>

  <!-- ══════════════════ SZERVEREK TAB ══════════════════ -->
  <div id="tab-servers" class="tab-content active">

    <!-- Stats -->
    <div class="stats">
      <div class="stat-card">
        <div class="val"><?= $total ?></div>
        <div class="lbl">Összes szerver</div>
      </div>
      <div class="stat-card">
        <div class="val" style="color:var(--green)"><?= $running ?></div>
        <div class="lbl">Fut</div>
      </div>
      <div class="stat-card">
        <div class="val" style="color:var(--text3)"><?= $stopped ?></div>
        <div class="lbl">Leállítva</div>
      </div>
      <div class="stat-card">
        <div class="val" style="color:var(--cf)"><?= $tunnels ?></div>
        <div class="lbl">CF Tunnel</div>
      </div>
      <div class="stat-card">
        <div class="val"><?= 8100 + $total * 2 ?></div>
        <div class="lbl">Következő port</div>
      </div>
    </div>

    <!-- Új szerver -->
    <div class="create-panel">
      <h2>➕ Új <span>Apache szerver</span> létrehozása</h2>
      <form method="POST" action="">
        <input type="hidden" name="action" value="create">
        <div class="form-row">
          <div class="form-group">
            <label>Szerver neve *</label>
            <input type="text" name="name" placeholder="pl. mysite" required pattern="[a-zA-Z0-9_-]+">
          </div>
          <div class="form-group">
            <label>Domain (opcionális)</label>
            <input type="text" name="domain" placeholder="pl. example.com">
          </div>
          <div class="form-group" style="justify-content:flex-end">
            <button type="submit" class="btn btn-primary">⚡ Szerver létrehozása</button>
          </div>
        </div>
      </form>
      <p style="margin-top:14px;font-size:0.8rem;color:var(--text3)">
        Minden létrehozott szerverhez automatikusan kap: egyedi portot, phpMyAdmin hozzáférést, MySQL adatbázist és webgyökeret.
      </p>
    </div>

    <!-- Szerver lista -->
    <div class="servers-header">
      <h2>🖥️ Szerverek (<?= $total ?>)</h2>
    </div>

    <?php if (empty($servers)): ?>
    <div class="empty">
      <div class="icon">🚀</div>
      <p>Még nincs szerver létrehozva</p>
      <small>Hozza létre az első szervert a fenti űrlap segítségével</small>
    </div>
    <?php else: ?>
    <div class="server-grid">
      <?php foreach ($servers as $srv): ?>
      <?php
        $status     = $srv['status'] ?? 'stopped';
        $name       = htmlspecialchars($srv['name']);
        $domain     = htmlspecialchars($srv['domain'] ?? '');
        $port       = $srv['port'];
        $pma_port   = $srv['pma_port'];
        $db_name    = htmlspecialchars($srv['db_name']);
        $db_user    = htmlspecialchars($srv['db_user']);
        $db_pass    = htmlspecialchars($srv['db_pass']);
        $webroot    = htmlspecialchars($srv['webroot']);
        $created    = $srv['created_at'] ?? '';
        $tunnel_id  = $srv['cf_tunnel_id'] ?? '';
        $tunnel_name= htmlspecialchars($srv['cf_tunnel_name'] ?? '');
        $has_tunnel = !empty($tunnel_id);
        $host       = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $host_ip    = explode(':', $host)[0];
      ?>
      <div class="server-card <?= $status ?>" id="card-<?= $name ?>">

        <!-- Header -->
        <div class="card-header" onclick="toggleCard('<?= $name ?>')">
          <div class="card-title">
            <span class="srv-status <?= $status ?>"></span>
            <span class="srv-name"><?= $name ?></span>
            <?php if ($domain): ?>
              <span class="srv-domain">→ <?= $domain ?></span>
            <?php endif; ?>
            <?php if ($status === 'running'): ?>
              <a href="http://<?= $host_ip ?>:<?= $port ?>" target="_blank" class="port-link" onclick="event.stopPropagation()">:<?= $port ?> ↗</a>
            <?php else: ?>
              <span style="color:var(--text3);font-size:0.8rem">:<?= $port ?></span>
            <?php endif; ?>
            <?php if ($has_tunnel): ?>
              <span class="cf-pill">☁️ Tunnel</span>
            <?php endif; ?>
          </div>
          <span class="toggle-icon">▼</span>
        </div>

        <!-- Body -->
        <div class="card-body">
          <div class="info-grid">
            <div class="info-item">
              <div class="key">Állapot</div>
              <div class="val <?= $status === 'running' ? 'green' : 'gray' ?>">
                <?= $status === 'running' ? '▶ Fut' : '⏹ Leállítva' ?>
              </div>
            </div>
            <div class="info-item">
              <div class="key">Web port</div>
              <div class="val">
                <?= $port ?>
                <button class="copy-btn" onclick="copyText('<?= $port ?>')">📋</button>
                <a href="http://<?= $host_ip ?>:<?= $port ?>" target="_blank" class="port-link" style="margin-left:auto">↗</a>
              </div>
            </div>
            <div class="info-item">
              <div class="key">phpMyAdmin port</div>
              <div class="val">
                <?= $pma_port ?>
                <a href="http://<?= $host_ip ?>:<?= $pma_port ?>" target="_blank" class="port-link" style="margin-left:auto">↗ PMA</a>
              </div>
            </div>
            <div class="info-item">
              <div class="key">Adatbázis</div>
              <div class="val"><?= $db_name ?><button class="copy-btn" onclick="copyText('<?= $db_name ?>')">📋</button></div>
            </div>
            <div class="info-item">
              <div class="key">DB felhasználó</div>
              <div class="val"><?= $db_user ?><button class="copy-btn" onclick="copyText('<?= $db_user ?>')">📋</button></div>
            </div>
            <div class="info-item">
              <div class="key">DB jelszó</div>
              <div class="val">
                <span id="pass-<?= $name ?>" style="filter:blur(4px);cursor:pointer" onclick="togglePass('<?= $name ?>')"><?= $db_pass ?></span>
                <button class="copy-btn" onclick="copyText('<?= $db_pass ?>')">📋</button>
              </div>
            </div>
            <div class="info-item" style="grid-column:1/-1">
              <div class="key">Webgyökér</div>
              <div class="val" style="font-size:0.8rem"><?= $webroot ?><button class="copy-btn" onclick="copyText('<?= $webroot ?>')">📋</button></div>
            </div>
          </div>

          <!-- Akciók -->
          <div class="actions">
            <?php if ($status !== 'running'): ?>
            <form method="POST" style="margin:0">
              <input type="hidden" name="action" value="start">
              <input type="hidden" name="server_name" value="<?= $name ?>">
              <button type="submit" class="btn btn-success btn-sm">▶ Indítás</button>
            </form>
            <?php else: ?>
            <form method="POST" style="margin:0">
              <input type="hidden" name="action" value="stop">
              <input type="hidden" name="server_name" value="<?= $name ?>">
              <button type="submit" class="btn btn-ghost btn-sm">⏹ Leállítás</button>
            </form>
            <?php endif; ?>

            <button class="btn btn-ghost btn-sm" onclick="toggleDomainForm('<?= $name ?>')">🌐 Domain</button>
            <button class="btn btn-danger btn-sm" onclick="confirmDelete('<?= $name ?>')">🗑 Törlés</button>
            <a href="http://<?= $host_ip ?>:<?= $pma_port ?>" target="_blank" class="btn btn-ghost btn-sm">🗄 phpMyAdmin</a>
          </div>

          <!-- Domain form -->
          <div class="domain-form" id="domain-form-<?= $name ?>" style="display:none">
            <form method="POST" style="display:flex;gap:8px;align-items:center;flex:1">
              <input type="hidden" name="action" value="set_domain">
              <input type="hidden" name="server_name" value="<?= $name ?>">
              <input type="text" name="domain" placeholder="pl. example.com" value="<?= $domain ?>">
              <button type="submit" class="btn btn-primary btn-sm">Mentés</button>
              <button type="button" class="btn btn-ghost btn-sm" onclick="toggleDomainForm('<?= $name ?>')">×</button>
            </form>
          </div>

          <!-- ── Cloudflare Tunnel szekció ── -->
          <div class="tunnel-box">
            <?php if ($has_tunnel): ?>
              <div class="tunnel-box-header">
                <div class="tunnel-box-title">☁️ Cloudflare Tunnel — aktív</div>
                <form method="POST" style="margin:0" onsubmit="return confirm('Biztosan törlöd a tunnelt?')">
                  <input type="hidden" name="action" value="tunnel_delete">
                  <input type="hidden" name="server_name" value="<?= $name ?>">
                  <button type="submit" class="btn btn-danger btn-sm">✕ Tunnel törlése</button>
                </form>
              </div>
              <div class="tunnel-meta">
                <div class="tunnel-meta-item">🔗 ID: <code><?= htmlspecialchars(substr($tunnel_id,0,16)) ?>...</code></div>
                <?php if ($tunnel_name): ?>
                  <div class="tunnel-meta-item">📛 <?= $tunnel_name ?></div>
                <?php endif; ?>
                <?php if ($domain): ?>
                  <div class="tunnel-meta-item">
                    🌐 <a href="https://<?= $domain ?>" target="_blank" style="color:var(--cf);text-decoration:none"><?= $domain ?> ↗</a>
                  </div>
                <?php endif; ?>
              </div>
            <?php else: ?>
              <div class="tunnel-box-header" style="margin-bottom:0">
                <div class="tunnel-box-title" style="color:var(--text3)">☁️ Cloudflare Tunnel — nincs beállítva</div>
              </div>
              <?php if ($cf_ok): ?>
                <div style="margin-top:14px">
                  <form method="POST">
                    <input type="hidden" name="action" value="tunnel_create">
                    <input type="hidden" name="server_name" value="<?= $name ?>">
                    <div class="tunnel-create-form">
                      <div class="form-group">
                        <label style="font-size:0.75rem;color:var(--text3)">Subdomain</label>
                        <input type="text" name="subdomain" value="<?= $name ?>" placeholder="<?= $name ?>" style="min-width:160px">
                        <div class="tunnel-domain-preview">→ <?= $name ?>.<?= htmlspecialchars($cf_cfg['base_domain'] ?? 'domain.com') ?></div>
                      </div>
                      <div class="form-group" style="justify-content:flex-end">
                        <button type="submit" class="btn btn-cf btn-sm">☁️ Tunnel létrehozása</button>
                      </div>
                    </div>
                  </form>
                </div>
              <?php else: ?>
                <p style="margin-top:10px;font-size:0.8rem;color:var(--text3)">
                  A Cloudflare tunnel használatához <a href="#" onclick="switchTab('cloudflare')" style="color:var(--cf)">állítsd be a Cloudflare API tokent →</a>
                </p>
              <?php endif; ?>
            <?php endif; ?>
          </div>

          <?php if ($created): ?>
          <p style="margin-top:14px;font-size:0.75rem;color:var(--text3)">
            Létrehozva: <?= date('Y. m. d. H:i', strtotime($created)) ?>
          </p>
          <?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

  </div><!-- /tab-servers -->

  <!-- ══════════════════ CLOUDFLARE TAB ══════════════════ -->
  <div id="tab-cloudflare" class="tab-content">

    <div class="cf-panel">
      <h2 style="color:var(--cf)">☁️ Cloudflare beállítások</h2>
      <p class="subtitle">Add meg a Cloudflare fiók adatait a tunnel és DNS automatizáláshoz.</p>

      <div class="alert alert-info">
        ℹ️ Az API tokenhez szükséges jogosultságok: <strong>Cloudflare Tunnel: Edit</strong> + <strong>DNS: Edit</strong>
      </div>

      <form method="POST" action="">
        <input type="hidden" name="action" value="cf_save">
        <div class="cf-grid">
          <div class="cf-form-group">
            <label>API Token</label>
            <input type="password" name="api_token"
                   placeholder="<?= ($cf_cfg['api_token_set'] ?? false) ? '(beállítva — hagyd üresen ha nem akarod változtatni)' : 'Cloudflare API token...' ?>">
            <div class="hint">My Profile → API Tokens → Create Token</div>
          </div>
          <div class="cf-form-group">
            <label>Account ID</label>
            <input type="text" name="account_id" value="<?= htmlspecialchars($cf_cfg['account_id'] ?? '') ?>" placeholder="abc123def456...">
            <div class="hint">Dashboard jobb oldalsáv</div>
          </div>
          <div class="cf-form-group">
            <label>Zone ID</label>
            <input type="text" name="zone_id" value="<?= htmlspecialchars($cf_cfg['zone_id'] ?? '') ?>" placeholder="xyz789...">
            <div class="hint">Domain → Overview → jobb oldalsáv</div>
          </div>
          <div class="cf-form-group">
            <label>Alap domain</label>
            <input type="text" name="base_domain" value="<?= htmlspecialchars($cf_cfg['base_domain'] ?? '') ?>" placeholder="pelda.hu">
            <div class="hint">Pl: pelda.hu → szerver.pelda.hu lesz a tunnel URL</div>
          </div>
        </div>
        <div style="display:flex;gap:10px;align-items:center">
          <button type="submit" class="btn btn-cf">💾 Mentés</button>
          <?php if ($cf_cfg['api_token_set'] ?? false): ?>
            <span style="font-size:0.85rem;color:var(--green)">✓ Token beállítva (<?= htmlspecialchars($cf_cfg['api_token_masked'] ?? '') ?>)</span>
          <?php endif; ?>
        </div>
      </form>
    </div>

    <div class="install-box">
      <h3>📦 cloudflared telepítése (ha még nincs)</h3>
      <pre>curl -L https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-amd64 \
  -o /usr/local/bin/cloudflared
chmod +x /usr/local/bin/cloudflared
cloudflared --version</pre>
    </div>

    <?php if ($tunnels > 0): ?>
    <div class="cf-panel" style="margin-top:24px">
      <h2 style="font-size:1rem;color:var(--text2);margin-bottom:16px">☁️ Aktív tunnelek (<?= $tunnels ?>)</h2>
      <?php foreach ($servers as $srv): if (empty($srv['cf_tunnel_id'])) continue; ?>
      <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 0;border-bottom:1px solid var(--border)">
        <div style="display:flex;align-items:center;gap:12px">
          <span class="cf-pill">☁️</span>
          <span style="font-weight:600;font-family:'JetBrains Mono',monospace"><?= htmlspecialchars($srv['name']) ?></span>
          <?php if ($srv['domain']): ?>
            <a href="https://<?= htmlspecialchars($srv['domain']) ?>" target="_blank" style="color:var(--cf);font-size:0.85rem;text-decoration:none">
              <?= htmlspecialchars($srv['domain']) ?> ↗
            </a>
          <?php endif; ?>
        </div>
        <span style="font-size:0.75rem;color:var(--text3)"><?= htmlspecialchars(substr($srv['cf_tunnel_id'],0,16)) ?>...</span>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

  </div><!-- /tab-cloudflare -->

</div>

<!-- ── Törlés dialog ── -->
<div class="overlay" id="deleteOverlay">
  <div class="dialog">
    <h3>🗑 Szerver törlése</h3>
    <p id="deleteMsg">Biztosan törli ezt a szervert? Ez az adatbázist, a tunnel-t és minden fájlt töröl!</p>
    <div class="dialog-actions">
      <button class="btn btn-ghost" onclick="closeDialog()">Mégsem</button>
      <form method="POST" style="margin:0" id="deleteForm">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="server_name" id="deleteServerName">
        <button type="submit" class="btn btn-danger">Igen, törlöm</button>
      </form>
    </div>
  </div>
</div>

<script>
// ── Tab váltás ────────────────────────────────────────────────────────────
function switchTab(name) {
  document.querySelectorAll('.tab-content').forEach(t => t.classList.remove('active'));
  document.querySelectorAll('.nav-tab').forEach(t => t.classList.remove('active'));
  document.getElementById('tab-' + name).classList.add('active');
  document.querySelectorAll('.nav-tab').forEach(t => {
    const label = name === 'servers' ? 'szerver' : 'cloud';
    if (t.textContent.toLowerCase().includes(label)) t.classList.add('active');
  });
}

// ── Kártya toggle ─────────────────────────────────────────────────────────
function toggleCard(name) {
  document.getElementById('card-' + name).classList.toggle('expanded');
}

// ── Domain form ───────────────────────────────────────────────────────────
function toggleDomainForm(name) {
  const f = document.getElementById('domain-form-' + name);
  f.style.display = f.style.display === 'none' ? 'flex' : 'none';
}

// ── Jelszó ────────────────────────────────────────────────────────────────
function togglePass(name) {
  const el = document.getElementById('pass-' + name);
  el.style.filter = el.style.filter ? '' : 'blur(4px)';
}

// ── Másolás ───────────────────────────────────────────────────────────────
function copyText(text) {
  navigator.clipboard.writeText(text).then(() => {
    const tip = document.createElement('div');
    tip.textContent = '✓ Másolva!';
    tip.style.cssText = 'position:fixed;top:20px;right:20px;background:#22c55e;color:white;padding:8px 16px;border-radius:8px;font-size:0.85rem;z-index:999';
    document.body.appendChild(tip);
    setTimeout(() => tip.remove(), 1800);
  });
}

// ── Törlés dialog ─────────────────────────────────────────────────────────
function confirmDelete(name) {
  document.getElementById('deleteMsg').textContent =
    `Biztosan törli a "${name}" szervert? Az adatbázis, a Cloudflare tunnel és minden webfájl törlésre kerül!`;
  document.getElementById('deleteServerName').value = name;
  document.getElementById('deleteOverlay').classList.add('active');
}
function closeDialog() {
  document.getElementById('deleteOverlay').classList.remove('active');
}
document.getElementById('deleteOverlay').addEventListener('click', function(e) {
  if (e.target === this) closeDialog();
});

// ── Subdomain preview frissítés ───────────────────────────────────────────
document.querySelectorAll('input[name="subdomain"]').forEach(input => {
  const preview = input.closest('form')?.querySelector('.tunnel-domain-preview');
  if (!preview) return;
  const base = preview.textContent.split('.').slice(1).join('.');
  input.addEventListener('input', () => {
    preview.textContent = '→ ' + (input.value || '...') + '.' + base;
  });
});

// ── Auto-expand új szerver ────────────────────────────────────────────────
<?php if ($message && strpos($message, 'létrehozva') !== false && !empty($servers)): ?>
const lastCard = document.querySelector('.server-card:last-child');
if (lastCard) { lastCard.classList.add('expanded'); lastCard.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
<?php endif; ?>
</script>
</body>
</html>