# linuxapacheserver

================================================================================
  HostPanel – Telepítési Útmutató
  Apache Virtuális Host Vezérlőpanel + Cloudflare Tunnel Integráció
  Forrás: github.com/domonkosadeo-ai/linuxapacheserver
================================================================================


1. ÁTTEKINTÉS
--------------------------------------------------------------------------------
A HostPanel egy webes vezérlőpanel, amellyel Apache virtuális hostokat kezelhetsz
grafikus felületen keresztül. Két fő komponensből áll:

  - app.py       Flask alapú REST API backend (Python 3). Kezeli az Apache
                 konfigurációt, MySQL adatbázisokat és a Cloudflare Tunnel
                 integrációt.

  - index.php    PHP alapú webes felhasználói felület, amely az API-n keresztül
                 kommunikál a backenddel.

Funkciók:
  - Virtuális Apache szerverek létrehozása, indítása, leállítása, törlése
  - Automatikus MySQL adatbázis és felhasználó létrehozás
  - phpMyAdmin integráció minden szerverhez
  - Cloudflare Tunnel automatikus beállítás (opcionális)
  - Automatikus DNS CNAME rekord létrehozás Cloudflare-en
  - Portkezelés (8100–8999 tartomány)

MEGJEGYZÉS: Ubuntu 22.04+ / Debian 12+ rendszerre tervezve.
            Root jogosultság szükséges a telepítéshez.


================================================================================
2. RENDSZERKÖVETELMÉNYEK
--------------------------------------------------------------------------------

  Operációs rendszer  : Ubuntu 22.04 LTS, Ubuntu 24.04 LTS, Debian 12+
  Python              : 3.10 vagy újabb
  PHP                 : 8.1 vagy újabb
  Apache2             : 2.4.x
  MySQL / MariaDB     : MySQL 8.0+ vagy MariaDB 10.6+
  Python csomagok     : flask, flask-cors, requests
  Jogosultság         : Root vagy sudo hozzáférés szükséges
  Portok              : 5000 (API backend), 8100-8999 (virtual hostok)


================================================================================
3. TELEPÍTÉS LÉPÉSRŐL LÉPÉSRE
--------------------------------------------------------------------------------

3.1  Fájlok letöltése GitHubról
---------------------------------
  git clone https://github.com/domonkosadeo-ai/linuxapacheserver.git
  
  cd linuxapacheserver

  [Ha nincs git: sudo apt install git -y]


3.2  Rendszercsomagok telepítése
----------------------------------
  sudo apt update && sudo apt upgrade -y

  sudo apt install -y apache2 php libapache2-mod-php php-mysql \
      python3 python3-pip python3-venv \
      mysql-server curl wget git


3.3  Apache modulok engedélyezése
------------------------------------
  sudo a2enmod rewrite headers proxy proxy_http
  sudo systemctl restart apache2


3.4  MySQL biztonságos beállítása
------------------------------------
  # Biztonságos telepítő varázsló futtatása
  sudo mysql_secure_installation

  # Root jelszó nélküli hozzáférés (szükséges az API-nak)
  sudo mysql -u root -e "ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket;"

  FIGYELEM: Az app.py "sudo mysql" paranccsal hoz létre adatbázisokat.
            Győződj meg róla, hogy a root auth_socket authentikációt használ!


3.5  Python virtuális környezet és függőségek
-----------------------------------------------
  # Könyvtár létrehozása
  sudo mkdir -p /var/hostpanel
  sudo chmod 755 /var/hostpanel

  # Virtuális környezet a projektben
  cd /path/to/linuxapacheserver
  python3 -m venv venv
  source venv/bin/activate

  # Python csomagok telepítése
  pip install flask flask-cors requests


3.6  Fájlok elhelyezése
-------------------------
  # Webroot könyvtárak létrehozása
  sudo mkdir -p /var/www/hostpanel/sites
  sudo mkdir -p /var/www/hostpanel/phpmyadmin

  # FONTOS: Az Apache alapértelmezett index.html törlése!
  # A repóban szerepel egy index.html (Ubuntu Apache tesztoldal), ezt TÖRÖLNI kell,
  # különben az Apache azt tölti be a PHP panel helyett, és a felület nem jelenik meg.
  sudo rm -f /var/www/html/index.html

  # PHP frontend másolása
  sudo cp index.php /var/www/html/index.php

  # Backend másolása
  sudo cp app.py /var/hostpanel/app.py


3.7  Apache konfiguráció a panelhez
--------------------------------------
  sudo nano /etc/apache2/sites-available/hostpanel.conf

  -- A fájl tartalma: ----------------------------------------------------------
  <VirtualHost *:80>
      ServerName localhost
      DocumentRoot /var/www/html
      <Directory /var/www/html>
          AllowOverride All
          Require all granted
      </Directory>
  </VirtualHost>
  ------------------------------------------------------------------------------

  sudo a2ensite hostpanel.conf
  sudo systemctl reload apache2


3.8  Backend kézi indítása (tesztelés)
----------------------------------------
  source /path/to/linuxapacheserver/venv/bin/activate
  sudo python3 /var/hostpanel/app.py

  Sikeres indítás esetén a kimenet:
    [HostPanel] API kulcs: abc123def456...
    [HostPanel] Backend indul: http://127.0.0.1:5000


================================================================================
4. AUTOMATIKUS INDÍTÁS (SYSTEMD SERVICE)
--------------------------------------------------------------------------------
  sudo nano /etc/systemd/system/hostpanel.service

  -- A fájl tartalma: ----------------------------------------------------------
  [Unit]
  Description=HostPanel API Backend
  After=network.target mysql.service
  Wants=mysql.service

  [Service]
  Type=simple
  User=root
  WorkingDirectory=/var/hostpanel
  ExecStart=/path/to/venv/bin/python3 /var/hostpanel/app.py
  Restart=always
  RestartSec=5
  StandardOutput=journal
  StandardError=journal

  [Install]
  WantedBy=multi-user.target
  ------------------------------------------------------------------------------

  # Service engedélyezése és indítása
  sudo systemctl daemon-reload
  sudo systemctl enable hostpanel
  sudo systemctl start hostpanel

  # Státusz ellenőrzése
  sudo systemctl status hostpanel


================================================================================
5. CLOUDFLARE TUNNEL BEÁLLÍTÁSA (OPCIONÁLIS)
--------------------------------------------------------------------------------
A Cloudflare Tunnel lehetővé teszi, hogy a helyi Apache szerverek az interneten
is elérhetők legyenek, NAT és portnyitás nélkül.

5.1  cloudflared telepítése
-----------------------------
  curl -L https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-amd64 \
      -o /usr/local/bin/cloudflared
  chmod +x /usr/local/bin/cloudflared
  cloudflared --version


5.2  API Token létrehozása Cloudflare-en
------------------------------------------
  1. Jelentkezz be: dash.cloudflare.com
  2. My Profile → API Tokens → Create Token
  3. Sablon: "Edit zone DNS" + add hozzá: Cloudflare Tunnel: Edit jogosultságot
  4. Mentsd el a tokent – csak egyszer látható!


5.3  Szükséges adatok
-----------------------
  API Token   : My Profile → API Tokens
  Account ID  : Dashboard jobb oldalsáv (bármely domainon)
  Zone ID     : Domain → Overview oldal, jobb oldalsáv
  Alap domain : pl. pelda.hu (a te domainod)


5.4  Beállítás a HostPanel felületen
--------------------------------------
  1. Nyisd meg: http://<szervered-IP-je>/
  2. Kattints a "Cloudflare" fülre
  3. Töltsd ki: API Token, Account ID, Zone ID, Alap domain
  4. Kattints a "Mentés" gombra


================================================================================
6. A PANEL HASZNÁLATA
--------------------------------------------------------------------------------

Új virtuális szerver létrehozása:
  1. Nyisd meg a HostPanel felületet a böngészőben
  2. A "Szerverek" fülön kattints az "+ Új szerver" gombra
  3. Add meg a szerver nevét (csak kisbetű, szám, aláhúzás)
  4. Opcionálisan add meg a domaint
  5. Kattints a "Létrehozás" gombra

  A rendszer automatikusan:
    - Létrehozza az Apache virtual host konfigurációt
    - Beállítja a MySQL adatbázist és felhasználót
    - Kiosztja a portot (8100–8999 tartományból)
    - Elindítja a virtual hostot

Cloudflare Tunnel csatolása szerverhez:
  1. Nyisd meg a szerver kártyáját a listában
  2. Kattints a "Tunnel létrehozása" gombra
  3. Add meg az aldomaint (pl. myapp → myapp.pelda.hu)
  4. A rendszer automatikusan létrehozza a tunnelt és a DNS rekordot


================================================================================
7. KÖNYVTÁRSTRUKTÚRA
--------------------------------------------------------------------------------

  /var/hostpanel/
  ├── hostpanel.db              SQLite adatbázis
  ├── api.key                   Generált API kulcs
  ├── app.py                    Flask backend
  └── cloudflare.json           Cloudflare beállítások

  /var/www/html/
  └── index.php                 HostPanel webes felület

  /var/www/hostpanel/
  ├── sites/                    Virtual host webrootok
  │   └── <szerver_neve>/       Minden szervernek saját mappa
  └── phpmyadmin/               phpMyAdmin példányok

  /etc/apache2/sites-available/
  └── hostpanel-<nev>.conf      Generált virtual host konfig


================================================================================
8. HIBAELHÁRÍTÁS
--------------------------------------------------------------------------------

  HIBA                          MEGOLDÁS
  ----------------------------  -------------------------------------------------
  Felület helyett Apache oldal  sudo rm /var/www/html/index.html  (ld. 3.6. pont)
  API nem elérhető              systemctl status hostpanel – fut-e a backend?
  MySQL hiba létrehozáskor      Root auth_socket-et használ-e? (ld. 3.4. pont)
  Apache nem indul újra         apache2ctl configtest – szintaxis ellenőrzés
  Cloudflare tunnel hiba        cloudflared telepítve van? API token helyes?
  Port már foglalt              ss -tlnp | grep 81  – szabad portok ellenőrzése
  Jogosultság hiba              Az app.py root jogot igényel a systemd service-nél

Napló megtekintése:
  sudo journalctl -u hostpanel -f                  # Backend napló
  sudo tail -f /var/log/apache2/error.log          # Apache napló
  sudo journalctl -u hostpanel-tunnel-* -f         # Tunnel napló


================================================================================
  Telepítés után a HostPanel elérhető: http://<szervered-IP-je>/
  Az API kulcs az első indításkor generálódik: /var/hostpanel/api.key
================================================================================
