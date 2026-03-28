#!/usr/bin/env python3
"""
HostPanel - Apache Virtual Host Manager Backend
Flask API szerver az Apache virtuális hostok kezeléséhez
Cloudflare Tunnel + DNS integráció
"""

import os
import json
import subprocess
import secrets
import string
import re
import requests as req
from flask import Flask, request, jsonify
from flask_cors import CORS
import sqlite3

app = Flask(__name__)
CORS(app)

DB_PATH          = "/var/hostpanel/hostpanel.db"
VHOSTS_DIR       = "/etc/apache2/sites-available"
WEBROOT_BASE     = "/var/www/hostpanel/sites"
PMA_BASE         = "/var/www/hostpanel/phpmyadmin"
PORT_START       = 8100
PORT_END         = 8999
API_KEY_FILE     = "/var/hostpanel/api.key"
CF_CONFIG_FILE   = "/var/hostpanel/cloudflare.json"

# ── DB inicializálás ────────────────────────────────────────────────────────

def get_db():
    conn = sqlite3.connect(DB_PATH)
    conn.row_factory = sqlite3.Row
    return conn

def init_db():
    os.makedirs(os.path.dirname(DB_PATH), exist_ok=True)
    conn = get_db()
    conn.executescript("""
        CREATE TABLE IF NOT EXISTS servers (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            name            TEXT    UNIQUE NOT NULL,
            domain          TEXT    DEFAULT '',
            port            INTEGER UNIQUE NOT NULL,
            status          TEXT    DEFAULT 'stopped',
            db_name         TEXT    NOT NULL,
            db_user         TEXT    NOT NULL,
            db_pass         TEXT    NOT NULL,
            pma_port        INTEGER UNIQUE NOT NULL,
            webroot         TEXT    NOT NULL,
            cf_tunnel_id    TEXT    DEFAULT '',
            cf_tunnel_name  TEXT    DEFAULT '',
            cf_dns_id       TEXT    DEFAULT '',
            created_at      DATETIME DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS cf_config (
            id              INTEGER PRIMARY KEY CHECK (id = 1),
            api_token       TEXT    DEFAULT '',
            account_id      TEXT    DEFAULT '',
            zone_id         TEXT    DEFAULT '',
            base_domain     TEXT    DEFAULT ''
        );
    """)
    # Alap sor a cf_config táblába
    conn.execute("INSERT OR IGNORE INTO cf_config (id) VALUES (1)")
    conn.commit()
    conn.close()

# ── Segédfüggvények ─────────────────────────────────────────────────────────

def load_api_key():
    if os.path.exists(API_KEY_FILE):
        with open(API_KEY_FILE) as f:
            return f.read().strip()
    key = secrets.token_hex(32)
    os.makedirs(os.path.dirname(API_KEY_FILE), exist_ok=True)
    with open(API_KEY_FILE, "w") as f:
        f.write(key)
    return key

API_KEY = None

def check_auth():
    global API_KEY
    if API_KEY is None:
        API_KEY = load_api_key()
    key = request.headers.get("X-API-Key", "")
    return key == API_KEY

def gen_password(length=16):
    chars = string.ascii_letters + string.digits
    return ''.join(secrets.choice(chars) for _ in range(length))

def get_used_ports():
    conn = get_db()
    rows = conn.execute("SELECT port, pma_port FROM servers").fetchall()
    conn.close()
    used = set()
    for r in rows:
        used.add(r["port"])
        used.add(r["pma_port"])
    return used

def next_free_port():
    used = get_used_ports()
    for p in range(PORT_START, PORT_END, 2):
        if p not in used and p + 1 not in used:
            return p, p + 1
    raise RuntimeError("Nincs szabad port!")

def run_cmd(cmd, check=True):
    result = subprocess.run(cmd, shell=True, capture_output=True, text=True)
    if check and result.returncode != 0:
        raise RuntimeError(f"Parancs hiba: {cmd}\n{result.stderr}")
    return result.stdout.strip()

def safe_name(name):
    return re.sub(r'[^a-z0-9_]', '', name.lower().replace('-', '_'))

def get_cf_config():
    conn = get_db()
    row = conn.execute("SELECT * FROM cf_config WHERE id=1").fetchone()
    conn.close()
    return dict(row) if row else {}

# ── Cloudflare API ──────────────────────────────────────────────────────────

def cf_headers(token):
    return {
        "Authorization": f"Bearer {token}",
        "Content-Type": "application/json"
    }

def cf_create_tunnel(name, token, account_id):
    """Cloudflare tunnel létrehozása"""
    tunnel_secret = secrets.token_hex(32)
    url = f"https://api.cloudflare.com/client/v4/accounts/{account_id}/cfd_tunnel"
    body = {
        "name": f"hostpanel-{name}",
        "tunnel_secret": tunnel_secret,
        "config_src": "cloudflare"
    }
    r = req.post(url, headers=cf_headers(token), json=body, timeout=15)
    data = r.json()
    if not data.get("success"):
        raise RuntimeError(f"Tunnel létrehozás hiba: {data.get('errors')}")
    return data["result"]["id"], data["result"]["name"]

def cf_delete_tunnel(tunnel_id, token, account_id):
    """Cloudflare tunnel törlése"""
    # Először cleanup
    url = f"https://api.cloudflare.com/client/v4/accounts/{account_id}/cfd_tunnel/{tunnel_id}/connections"
    req.delete(url, headers=cf_headers(token), timeout=15)
    # Majd törlés
    url = f"https://api.cloudflare.com/client/v4/accounts/{account_id}/cfd_tunnel/{tunnel_id}"
    r = req.delete(url, headers=cf_headers(token), timeout=15)
    return r.json().get("success", False)

def cf_configure_tunnel_ingress(tunnel_id, name, port, token, account_id):
    """Tunnel ingress beállítása (melyik porthoz irányít)"""
    url = f"https://api.cloudflare.com/client/v4/accounts/{account_id}/cfd_tunnel/{tunnel_id}/configurations"
    body = {
        "config": {
            "ingress": [
                {
                    "service": f"http://localhost:{port}"
                }
            ]
        }
    }
    r = req.put(url, headers=cf_headers(token), json=body, timeout=15)
    data = r.json()
    if not data.get("success"):
        raise RuntimeError(f"Tunnel konfig hiba: {data.get('errors')}")

def cf_create_dns(tunnel_id, subdomain, zone_id, base_domain, token):
    """DNS CNAME rekord létrehozása a tunnelhez"""
    url = f"https://api.cloudflare.com/client/v4/zones/{zone_id}/dns_records"
    body = {
        "type": "CNAME",
        "name": subdomain,
        "content": f"{tunnel_id}.cfargotunnel.com",
        "proxied": True,
        "ttl": 1
    }
    r = req.post(url, headers=cf_headers(token), json=body, timeout=15)
    data = r.json()
    if not data.get("success"):
        raise RuntimeError(f"DNS létrehozás hiba: {data.get('errors')}")
    return data["result"]["id"]

def cf_delete_dns(dns_id, zone_id, token):
    """DNS rekord törlése"""
    url = f"https://api.cloudflare.com/client/v4/zones/{zone_id}/dns_records/{dns_id}"
    r = req.delete(url, headers=cf_headers(token), timeout=15)
    return r.json().get("success", False)

def cf_run_tunnel(tunnel_id, token, account_id):
    """cloudflared démon indítása systemd service-ként"""
    service_name = f"hostpanel-tunnel-{tunnel_id[:8]}"
    # Token lekérése
    url = f"https://api.cloudflare.com/client/v4/accounts/{account_id}/cfd_tunnel/{tunnel_id}/token"
    r = req.get(url, headers=cf_headers(token), timeout=15)
    data = r.json()
    if not data.get("success"):
        raise RuntimeError(f"Tunnel token hiba: {data.get('errors')}")
    tunnel_token = data["result"]

    service_content = f"""[Unit]
Description=HostPanel Cloudflare Tunnel {tunnel_id[:8]}
After=network.target

[Service]
Type=simple
ExecStart=/usr/local/bin/cloudflared tunnel --no-autoupdate run --token {tunnel_token}
Restart=always
RestartSec=5
User=root

[Install]
WantedBy=multi-user.target
"""
    service_path = f"/etc/systemd/system/{service_name}.service"
    with open(service_path, "w") as f:
        f.write(service_content)

    run_cmd("systemctl daemon-reload", check=False)
    run_cmd(f"systemctl enable {service_name}", check=False)
    run_cmd(f"systemctl start {service_name}", check=False)
    return service_name

def cf_stop_tunnel_service(tunnel_id):
    """Tunnel systemd service leállítása és törlése"""
    service_name = f"hostpanel-tunnel-{tunnel_id[:8]}"
    run_cmd(f"systemctl stop {service_name}", check=False)
    run_cmd(f"systemctl disable {service_name}", check=False)
    service_path = f"/etc/systemd/system/{service_name}.service"
    if os.path.exists(service_path):
        os.remove(service_path)
    run_cmd("systemctl daemon-reload", check=False)

# ── Apache vhost kezelés ────────────────────────────────────────────────────

def write_vhost(server):
    name    = server["name"]
    port    = server["port"]
    domain  = server["domain"]
    webroot = server["webroot"]

    server_name_line = f"ServerName {domain}" if domain else "ServerName localhost"
    alias_line = f"ServerAlias www.{domain}" if domain else ""

    conf = f"""# HostPanel - {name}
Listen {port}

<VirtualHost *:{port}>
    {server_name_line}
    {"" + alias_line if alias_line else ""}
    DocumentRoot {webroot}

    <Directory {webroot}>
        Options Indexes FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog /var/log/apache2/hostpanel-{name}-error.log
    CustomLog /var/log/apache2/hostpanel-{name}-access.log combined

    <IfModule mod_php.c>
        php_admin_value open_basedir {webroot}:/tmp
    </IfModule>
</VirtualHost>
"""
    conf_path = f"{VHOSTS_DIR}/hostpanel-{name}.conf"
    with open(conf_path, "w") as f:
        f.write(conf)
    return conf_path

def write_pma_vhost(server):
    name     = server["name"]
    pma_port = server["pma_port"]
    pma_dir  = f"{PMA_BASE}/{name}"

    conf = f"""# HostPanel phpMyAdmin - {name}
Listen {pma_port}

<VirtualHost *:{pma_port}>
    ServerName localhost
    DocumentRoot {pma_dir}

    <Directory {pma_dir}>
        Options FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog /var/log/apache2/hostpanel-{name}-pma-error.log
</VirtualHost>
"""
    conf_path = f"{VHOSTS_DIR}/hostpanel-{name}-pma.conf"
    with open(conf_path, "w") as f:
        f.write(conf)
    return conf_path

def setup_pma(server):
    name    = server["name"]
    pma_dir = f"{PMA_BASE}/{name}"
    os.makedirs(pma_dir, exist_ok=True)
    run_cmd(f"cp -rL /usr/share/phpmyadmin/. {pma_dir}/", check=False)
    # pmahomme téma másolása ha hiányzik
    if not os.path.exists(f"{pma_dir}/themes/pmahomme"):
        run_cmd(f"cp -rL /usr/share/phpmyadmin/themes/pmahomme {pma_dir}/themes/", check=False)
    run_cmd(f"chown -R www-data:www-data {pma_dir}", check=False)
    run_cmd(f"chmod -R 755 {pma_dir}", check=False)

    blowfish = secrets.token_hex(16)
    pma_config = f"""<?php
$cfg['blowfish_secret'] = '{blowfish}';
$i = 0;
$i++;
$cfg['Servers'][$i]['auth_type'] = 'cookie';
$cfg['Servers'][$i]['host'] = 'localhost';
$cfg['Servers'][$i]['compress'] = false;
$cfg['Servers'][$i]['AllowNoPassword'] = false;
$cfg['DefaultLang'] = 'hu';
$cfg['ServerDefault'] = 1;
$cfg['UploadDir'] = '';
$cfg['SaveDir'] = '';
?>
"""
    with open(f"{pma_dir}/config.inc.php", "w") as f:
        f.write(pma_config)

def setup_database(server):
    db_name = server["db_name"]
    db_user = server["db_user"]
    db_pass = server["db_pass"]
    sql = f"""
CREATE DATABASE IF NOT EXISTS `{db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '{db_user}'@'localhost' IDENTIFIED BY '{db_pass}';
GRANT ALL PRIVILEGES ON `{db_name}`.* TO '{db_user}'@'localhost';
FLUSH PRIVILEGES;
"""
    result = subprocess.run(["sudo", "mysql", "-u", "root"],
                            input=sql, capture_output=True, text=True)
    if result.returncode != 0:
        result = subprocess.run(["mysql", "-u", "root"],
                                input=sql, capture_output=True, text=True)
    return result.returncode == 0

def create_webroot(server):
    webroot = server["webroot"]
    name    = server["name"]
    db_user = server["db_user"]
    db_name = server["db_name"]
    os.makedirs(webroot, exist_ok=True)

    index_php = f"""<?php ?>
<!DOCTYPE html>
<html lang="hu">
<head>
<meta charset="UTF-8">
<title>{name} - Webhely</title>
<style>
  body {{ font-family: sans-serif; max-width: 800px; margin: 50px auto; padding: 20px; }}
  .info {{ background: #f0f8ff; border: 1px solid #b0d4f1; border-radius: 8px; padding: 20px; }}
  code {{ background: #eee; padding: 2px 6px; border-radius: 3px; }}
</style>
</head>
<body>
<h1>🌐 {name}</h1>
<div class="info">
  <h2>Szerver sikeresen létrehozva!</h2>
  <p><strong>Szerver neve:</strong> {name}</p>
  <p><strong>Port:</strong> {server["port"]}</p>
  <p><strong>Adatbázis:</strong> <code>{db_name}</code></p>
  <p><strong>DB felhasználó:</strong> <code>{db_user}</code></p>
</div>
<p>Töltsd fel a fájljaidat ide: <code>{webroot}</code></p>
</body>
</html>
"""
    with open(f"{webroot}/index.php", "w") as f:
        f.write(index_php)

    htaccess = """Options -Indexes
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [QSA,L]
"""
    with open(f"{webroot}/.htaccess", "w") as f:
        f.write(htaccess)
    run_cmd(f"chown -R www-data:www-data {webroot}", check=False)

# ── Auth middleware ─────────────────────────────────────────────────────────

@app.before_request
def auth_middleware():
    if request.endpoint in ("health", "get_api_key_info"):
        return
    if not check_auth():
        return jsonify({"error": "Hitelesítés sikertelen"}), 401

# ── Alap végpontok ──────────────────────────────────────────────────────────

@app.route("/health")
def health():
    return jsonify({"status": "ok", "service": "HostPanel API"})

@app.route("/api/key-info")
def get_api_key_info():
    if request.remote_addr not in ("127.0.0.1", "::1"):
        return jsonify({"error": "Csak helyi hozzáférés"}), 403
    global API_KEY
    if API_KEY is None:
        API_KEY = load_api_key()
    return jsonify({"api_key": API_KEY})

# ── Cloudflare konfig végpontok ─────────────────────────────────────────────

@app.route("/api/cloudflare/config", methods=["GET"])
def get_cf_config_endpoint():
    cfg = get_cf_config()
    # API tokent részlegesen elrejtjük
    if cfg.get("api_token"):
        t = cfg["api_token"]
        cfg["api_token_masked"] = t[:6] + "****" + t[-4:] if len(t) > 10 else "****"
        cfg["api_token_set"] = True
    else:
        cfg["api_token_masked"] = ""
        cfg["api_token_set"] = False
    cfg.pop("api_token", None)
    return jsonify(cfg)

@app.route("/api/cloudflare/config", methods=["POST"])
def set_cf_config():
    data = request.json or {}
    conn = get_db()
    conn.execute("""
        UPDATE cf_config SET
            api_token   = COALESCE(NULLIF(?, ''), api_token),
            account_id  = COALESCE(NULLIF(?, ''), account_id),
            zone_id     = COALESCE(NULLIF(?, ''), zone_id),
            base_domain = COALESCE(NULLIF(?, ''), base_domain)
        WHERE id = 1
    """, (
        data.get("api_token", ""),
        data.get("account_id", ""),
        data.get("zone_id", ""),
        data.get("base_domain", "")
    ))
    conn.commit()
    conn.close()
    return jsonify({"success": True})

@app.route("/api/cloudflare/verify", methods=["GET"])
def verify_cf_config():
    """Cloudflare API token ellenőrzése"""
    cfg = get_cf_config()
    if not cfg.get("api_token"):
        return jsonify({"valid": False, "error": "Nincs API token beállítva"})
    try:
        r = req.get(
            "https://api.cloudflare.com/client/v4/user/tokens/verify",
            headers=cf_headers(cfg["api_token"]),
            timeout=10
        )
        data = r.json()
        return jsonify({"valid": data.get("success", False), "status": data.get("result", {}).get("status")})
    except Exception as e:
        return jsonify({"valid": False, "error": str(e)})

# ── Tunnel végpontok ─────────────────────────────────────────────────────────

@app.route("/api/servers/<name>/tunnel", methods=["POST"])
def create_tunnel(name):
    """Tunnel létrehozása egy meglévő szerverhez"""
    conn = get_db()
    row = conn.execute("SELECT * FROM servers WHERE name=?", (name,)).fetchone()
    if not row:
        conn.close()
        return jsonify({"error": "Szerver nem található"}), 404

    server = dict(row)
    if server.get("cf_tunnel_id"):
        conn.close()
        return jsonify({"error": "Már van tunnel ehhez a szerverhez"}), 409

    cfg = get_cf_config()
    if not cfg.get("api_token") or not cfg.get("account_id"):
        conn.close()
        return jsonify({"error": "Cloudflare API token és Account ID szükséges"}), 400

    data = request.json or {}
    subdomain = data.get("subdomain", name).strip()
    base_domain = cfg.get("base_domain", "")

    errors = []
    tunnel_id = ""
    tunnel_name = ""
    dns_id = ""
    full_domain = f"{subdomain}.{base_domain}" if base_domain else ""

    try:
        # 1. Tunnel létrehozása
        tunnel_id, tunnel_name = cf_create_tunnel(name, cfg["api_token"], cfg["account_id"])

        # 2. Tunnel ingress beállítása (a szerver portjára)
        cf_configure_tunnel_ingress(tunnel_id, name, server["port"], cfg["api_token"], cfg["account_id"])

        # 3. DNS rekord létrehozása ha van zone_id és base_domain
        if cfg.get("zone_id") and base_domain:
            dns_id = cf_create_dns(tunnel_id, subdomain, cfg["zone_id"], base_domain, cfg["api_token"])
            # Apache domain frissítése
            server["domain"] = full_domain
            write_vhost(server)
            run_cmd("systemctl reload apache2", check=False)
            conn.execute("UPDATE servers SET domain=? WHERE name=?", (full_domain, name))

        # 4. cloudflared service indítása
        cf_run_tunnel(tunnel_id, cfg["api_token"], cfg["account_id"])

        # 5. DB mentés
        conn.execute("""
            UPDATE servers SET cf_tunnel_id=?, cf_tunnel_name=?, cf_dns_id=? WHERE name=?
        """, (tunnel_id, tunnel_name, dns_id, name))
        conn.commit()

    except Exception as e:
        errors.append(str(e))
        conn.rollback()
        conn.close()
        return jsonify({"error": str(e), "warnings": errors}), 500

    conn.close()
    return jsonify({
        "success": True,
        "tunnel_id": tunnel_id,
        "tunnel_name": tunnel_name,
        "dns_id": dns_id,
        "domain": full_domain,
        "warnings": errors if errors else None
    })

@app.route("/api/servers/<name>/tunnel", methods=["DELETE"])
def delete_tunnel(name):
    """Tunnel törlése"""
    conn = get_db()
    row = conn.execute("SELECT * FROM servers WHERE name=?", (name,)).fetchone()
    if not row:
        conn.close()
        return jsonify({"error": "Szerver nem található"}), 404

    server = dict(row)
    tunnel_id = server.get("cf_tunnel_id", "")
    dns_id = server.get("cf_dns_id", "")

    if not tunnel_id:
        conn.close()
        return jsonify({"error": "Nincs tunnel ehhez a szerverhez"}), 404

    cfg = get_cf_config()
    errors = []

    try:
        # 1. systemd service leállítása
        cf_stop_tunnel_service(tunnel_id)
    except Exception as e:
        errors.append(f"Service leállítás hiba: {e}")

    try:
        # 2. DNS rekord törlése
        if dns_id and cfg.get("zone_id"):
            cf_delete_dns(dns_id, cfg["zone_id"], cfg["api_token"])
    except Exception as e:
        errors.append(f"DNS törlés hiba: {e}")

    try:
        # 3. Tunnel törlése Cloudflare-ből
        if cfg.get("api_token") and cfg.get("account_id"):
            cf_delete_tunnel(tunnel_id, cfg["api_token"], cfg["account_id"])
    except Exception as e:
        errors.append(f"Tunnel törlés hiba: {e}")

    # 4. DB törlés
    conn.execute("""
        UPDATE servers SET cf_tunnel_id='', cf_tunnel_name='', cf_dns_id='' WHERE name=?
    """, (name,))
    conn.commit()
    conn.close()

    return jsonify({"success": True, "warnings": errors if errors else None})

@app.route("/api/servers/<name>/tunnel/status", methods=["GET"])
def tunnel_status(name):
    """Tunnel státusz lekérdezése"""
    conn = get_db()
    row = conn.execute("SELECT * FROM servers WHERE name=?", (name,)).fetchone()
    conn.close()
    if not row:
        return jsonify({"error": "Szerver nem található"}), 404

    server = dict(row)
    tunnel_id = server.get("cf_tunnel_id", "")
    if not tunnel_id:
        return jsonify({"has_tunnel": False})

    cfg = get_cf_config()
    service_name = f"hostpanel-tunnel-{tunnel_id[:8]}"

    # systemd státusz
    result = subprocess.run(
        f"systemctl is-active {service_name}",
        shell=True, capture_output=True, text=True
    )
    service_active = result.stdout.strip() == "active"

    # Cloudflare státusz
    cf_status = "unknown"
    try:
        url = f"https://api.cloudflare.com/client/v4/accounts/{cfg['account_id']}/cfd_tunnel/{tunnel_id}"
        r = req.get(url, headers=cf_headers(cfg["api_token"]), timeout=10)
        data = r.json()
        if data.get("success"):
            cf_status = data["result"].get("status", "unknown")
    except Exception:
        pass

    return jsonify({
        "has_tunnel": True,
        "tunnel_id": tunnel_id,
        "tunnel_name": server.get("cf_tunnel_name", ""),
        "service_active": service_active,
        "cf_status": cf_status,
        "domain": server.get("domain", "")
    })

# ── Szerver végpontok ───────────────────────────────────────────────────────

@app.route("/api/servers", methods=["GET"])
def list_servers():
    conn = get_db()
    rows = conn.execute("SELECT * FROM servers ORDER BY id").fetchall()
    conn.close()
    return jsonify([dict(r) for r in rows])

@app.route("/api/servers", methods=["POST"])
def create_server():
    data = request.json or {}
    raw_name = data.get("name", "").strip()
    if not raw_name:
        return jsonify({"error": "Szerver név szükséges"}), 400

    name = safe_name(raw_name)
    if not name:
        return jsonify({"error": "Érvénytelen szerver név"}), 400

    conn = get_db()
    existing = conn.execute("SELECT id FROM servers WHERE name=?", (name,)).fetchone()
    if existing:
        conn.close()
        return jsonify({"error": f"'{name}' nevű szerver már létezik"}), 409

    try:
        port, pma_port = next_free_port()
    except RuntimeError as e:
        conn.close()
        return jsonify({"error": str(e)}), 500

    db_name = f"hp_{name}"
    db_user = f"hp_{name}"[:32]
    db_pass = gen_password()
    webroot = f"{WEBROOT_BASE}/{name}"

    server = {
        "name": name,
        "domain": data.get("domain", "").strip(),
        "port": port,
        "pma_port": pma_port,
        "db_name": db_name,
        "db_user": db_user,
        "db_pass": db_pass,
        "webroot": webroot,
        "status": "stopped",
    }

    errors = []

    try:
        create_webroot(server)
    except Exception as e:
        errors.append(f"Webroot hiba: {e}")

    try:
        if not setup_database(server):
            errors.append("Adatbázis létrehozás sikertelen")
    except Exception as e:
        errors.append(f"DB hiba: {e}")

    try:
        setup_pma(server)
    except Exception as e:
        errors.append(f"phpMyAdmin hiba: {e}")

    try:
        write_vhost(server)
        write_pma_vhost(server)
        run_cmd(f"a2ensite hostpanel-{name}.conf", check=False)
        run_cmd(f"a2ensite hostpanel-{name}-pma.conf", check=False)
        run_cmd("systemctl reload apache2", check=False)
    except Exception as e:
        errors.append(f"Apache konfig hiba: {e}")

    conn.execute("""
        INSERT INTO servers (name, domain, port, status, db_name, db_user, db_pass, pma_port, webroot)
        VALUES (?, ?, ?, 'running', ?, ?, ?, ?, ?)
    """, (name, server["domain"], port, db_name, db_user, db_pass, pma_port, webroot))
    conn.commit()
    conn.close()

    return jsonify({
        "success": True,
        "server": server,
        "warnings": errors if errors else None
    }), 201

@app.route("/api/servers/<name>/start", methods=["POST"])
def start_server(name):
    conn = get_db()
    row = conn.execute("SELECT * FROM servers WHERE name=?", (name,)).fetchone()
    if not row:
        conn.close()
        return jsonify({"error": "Szerver nem található"}), 404
    try:
        run_cmd(f"a2ensite hostpanel-{name}.conf", check=False)
        run_cmd(f"a2ensite hostpanel-{name}-pma.conf", check=False)
        run_cmd("systemctl reload apache2", check=False)
        conn.execute("UPDATE servers SET status='running' WHERE name=?", (name,))
        conn.commit()
        conn.close()
        return jsonify({"success": True, "status": "running"})
    except Exception as e:
        conn.close()
        return jsonify({"error": str(e)}), 500

@app.route("/api/servers/<name>/stop", methods=["POST"])
def stop_server(name):
    conn = get_db()
    row = conn.execute("SELECT * FROM servers WHERE name=?", (name,)).fetchone()
    if not row:
        conn.close()
        return jsonify({"error": "Szerver nem található"}), 404
    try:
        run_cmd(f"a2dissite hostpanel-{name}.conf", check=False)
        run_cmd(f"a2dissite hostpanel-{name}-pma.conf", check=False)
        run_cmd("systemctl reload apache2", check=False)
        conn.execute("UPDATE servers SET status='stopped' WHERE name=?", (name,))
        conn.commit()
        conn.close()
        return jsonify({"success": True, "status": "stopped"})
    except Exception as e:
        conn.close()
        return jsonify({"error": str(e)}), 500

@app.route("/api/servers/<name>/domain", methods=["PUT"])
def set_domain(name):
    conn = get_db()
    row = conn.execute("SELECT * FROM servers WHERE name=?", (name,)).fetchone()
    if not row:
        conn.close()
        return jsonify({"error": "Szerver nem található"}), 404

    domain = (request.json or {}).get("domain", "").strip()
    server = dict(row)
    server["domain"] = domain

    try:
        write_vhost(server)
        run_cmd("systemctl reload apache2", check=False)
        conn.execute("UPDATE servers SET domain=? WHERE name=?", (domain, name))
        conn.commit()
        conn.close()
        return jsonify({"success": True, "domain": domain})
    except Exception as e:
        conn.close()
        return jsonify({"error": str(e)}), 500

@app.route("/api/servers/<name>", methods=["DELETE"])
def delete_server(name):
    conn = get_db()
    row = conn.execute("SELECT * FROM servers WHERE name=?", (name,)).fetchone()
    if not row:
        conn.close()
        return jsonify({"error": "Szerver nem található"}), 404

    server = dict(row)
    errors = []

    # Tunnel törlése ha van
    if server.get("cf_tunnel_id"):
        cfg = get_cf_config()
        try:
            cf_stop_tunnel_service(server["cf_tunnel_id"])
        except Exception as e:
            errors.append(str(e))
        try:
            if server.get("cf_dns_id") and cfg.get("zone_id"):
                cf_delete_dns(server["cf_dns_id"], cfg["zone_id"], cfg["api_token"])
        except Exception as e:
            errors.append(str(e))
        try:
            if cfg.get("api_token") and cfg.get("account_id"):
                cf_delete_tunnel(server["cf_tunnel_id"], cfg["api_token"], cfg["account_id"])
        except Exception as e:
            errors.append(str(e))

    run_cmd(f"a2dissite hostpanel-{name}.conf", check=False)
    run_cmd(f"a2dissite hostpanel-{name}-pma.conf", check=False)
    run_cmd("systemctl reload apache2", check=False)

    for f_path in [f"{VHOSTS_DIR}/hostpanel-{name}.conf",
                   f"{VHOSTS_DIR}/hostpanel-{name}-pma.conf"]:
        try:
            if os.path.exists(f_path):
                os.remove(f_path)
        except Exception as e:
            errors.append(str(e))

    try:
        sql = f"""
DROP DATABASE IF EXISTS `{server["db_name"]}`;
DROP USER IF EXISTS '{server["db_user"]}'@'localhost';
FLUSH PRIVILEGES;
"""
        subprocess.run(["sudo", "mysql", "-u", "root"], input=sql,
                       capture_output=True, text=True)
    except Exception as e:
        errors.append(f"DB törlés hiba: {e}")

    conn.execute("DELETE FROM servers WHERE name=?", (name,))
    conn.commit()
    conn.close()
    return jsonify({"success": True, "warnings": errors if errors else None})

@app.route("/api/servers/<name>", methods=["GET"])
def get_server(name):
    conn = get_db()
    row = conn.execute("SELECT * FROM servers WHERE name=?", (name,)).fetchone()
    conn.close()
    if not row:
        return jsonify({"error": "Szerver nem található"}), 404
    return jsonify(dict(row))

if __name__ == "__main__":
    init_db()
    API_KEY = load_api_key()
    print(f"[HostPanel] API kulcs: {API_KEY}")
    print("[HostPanel] Backend indul: http://127.0.0.1:5000")
    app.run(host="127.0.0.1", port=5000, debug=False)