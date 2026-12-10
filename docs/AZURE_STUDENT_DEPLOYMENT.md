# Deploy Atok MDRRM System to an Azure VM

This walkthrough deploys a **fresh classroom/demo copy** of this PHP and MySQL project to one Ubuntu Linux virtual machine (VM). It covers Azure account and VM creation, SSH, Apache/PHP/MySQL, safe first login, and Azure's free built-in DNS name. It assumes you do **not** own a domain, so the site runs over plain HTTP — see Step 11 for what that means and how to add HTTPS later.

> **Important:** This is a student deployment guide, not a production security certification. The project includes disaster and household records. Do not put real resident or operational data online without approval from the data owner, an institutional privacy/security review, a backup and recovery plan, and a maintained hosting plan. Use fictional data for class demonstrations.
>
> **HTTP caution:** Without a domain the site has no HTTPS certificate, so sign-in passwords and all other traffic travel unencrypted. Treat this as a demonstration deployment, use a password you do not reuse anywhere else, and never enter real resident data.

## What you need

- An Azure subscription you are allowed to use. Check your student offer's current balance, eligible VM sizes, regions, and expiry before creating resources. Azure prices vary; this guide does not promise that any component is free.
- A computer with a terminal (macOS/Linux Terminal or Windows PowerShell) and this project folder.
- No domain is required for this guide: it uses the free DNS name label Azure attaches to the VM's public IP (for example, `atok-vm.southeastasia.cloudapp.azure.com`). Azure does not sell domain names; if you later want HTTPS you will need a purchased domain or a free subdomain such as `yourname.duckdns.org`.
- An email address you can access for account recovery.

The example values below are placeholders. Replace them everywhere:

| Placeholder | Example | Replace with |
|---|---|---|
| `RESOURCE_GROUP` | `atok-class-demo-rg` | A resource group name |
| `VM_NAME` | `atok-class-demo-vm` | A VM name |
| `azureuser` | `azureuser` | The Linux administrator username created for the VM |
| `YOUR_PUBLIC_IP` | `203.0.113.10` | Your current public IPv4 address, with `/32` for firewall rules |
| `DNS_LABEL` | `atok-vm` | The DNS name label you give the VM's public IP in Step 9; the full name is `DNS_LABEL.REGION.cloudapp.azure.com` |
| `YOUR_EMAIL` | `student@example.edu` | Your own staff sign-in email |

## 1. Create an Azure student subscription and watch costs

1. Open the [Azure portal](https://portal.azure.com) and sign in with your school or personal Azure account.
2. Confirm the subscription you intend to use. Review its student credit, expiry, allowed regions, and VM quota.
3. Before deploying, open **Cost Management + Billing** and create a small monthly budget with email alerts (for example, at 50%, 80%, and 100% of the amount you can spend).
4. Treat budget notifications as warnings, **not an automatic spending cap**. Microsoft says budgets do not stop resources and cost data/alerts can be delayed. Check the actual current prices for the VM, public IP, disk, bandwidth, and DNS before continuing.

If you only need the site during class, stop and **deallocate** the VM after the demonstration. Shutting down Ubuntu inside the VM is not the same as deallocating the Azure VM.

### Keeping it effectively free for a short-lived deployment

Azure for Students gives a credit balance (typically $100 for 12 months, no credit card) instead of a permanently free VM, so "free" means spending little of it. Approximate costs for this deployment:

| Item | While the VM is running | While the VM is deallocated |
|---|---|---|
| VM compute (small B-series burstable) | ~$0.01–0.02/hour | $0 |
| OS disk (30 GB) | ~$1–2/month | still ~$1–2/month |
| Static public IP | ~$3–4/month | still ~$3–4/month |
| DNS name label; outbound bandwidth under 100 GB/month | $0 | $0 |

Prices change; check the estimate Azure shows and current pricing pages. Two habits keep the total near zero:

1. **Deallocate whenever the site is not needed.** Compute is the largest cost and a deallocated VM charges nothing for it. A few hours of demos per week costs cents. Set **Auto-shutdown** on the VM (VM > Operations > Auto-shutdown, free) so the VM deallocates daily at a fixed time even if you forget.
2. **Know what still bills while stopped.** The OS disk and public IP keep charging (~$4–5/month together). For literally $0 between demos you can delete the public IP when stopping — but a recreated IP gets a new address, so you must re-enter the DNS name label, update the Apache `ServerName`, and update the CARTO key hostname restriction. For a class-length deployment, leaving the IP in place and spending the credit is usually the better trade.

With those habits the whole semester typically stays under the student credit, and Step 14 (deleting the resource group) ends every charge when the deployment is no longer needed.

## 2. Create the Linux VM in the Azure portal

1. In the Azure portal search bar, search for **Virtual machines**, open it, then choose **Create > Azure virtual machine**.
2. On **Basics**:
   - Choose your subscription.
   - Choose **Create new** for the resource group and enter `RESOURCE_GROUP`.
   - Enter `VM_NAME`.
   - Choose a region allowed by your subscription and close to your audience.
   - Choose a current Ubuntu Server LTS image, such as **Ubuntu Server 24.04 LTS - x64 Gen2**, if available. If your subscription does not offer it, use a supported Ubuntu LTS that provides PHP 8.1 or newer.
   - Select a low-cost VM size allowed by your student subscription. For a small PHP/MySQL class demo, choose at least 2 GiB RAM if available; check the price shown by Azure rather than assuming it is free.
3. Under **Administrator account**:
   - Choose **SSH public key** authentication, not password authentication.
   - Enter `azureuser` or another Linux username you will remember.
   - Choose **Generate new key pair** and give the key a recognizable name.
4. Under **Inbound port rules**, allow **SSH (22)** only for initial setup. If the portal offers a source restriction, select **My IP**. If the portal creates a broader SSH rule, edit it under **Networking** immediately and restrict its source to your IP before continuing. Do not open MySQL (3306) to the internet.
5. On the **Networking** tab, use a public IP so you can SSH in. Create/select a **Standard, static** public IP if the portal exposes those choices. A static IP is what Step 9 gives the free DNS name to, so the address never changes under you. Avoid opening HTTP until the application is configured and the demo password has been replaced.
6. Review the VM, disk, public IP, and estimated costs. Select **Review + create**, then **Create**.
7. When prompted, download the private key file (`.pem`) and store it somewhere private. Azure cannot give you the private key again. Never upload it to GitHub, email it, or put it in the project folder.
8. When deployment finishes, open the VM **Overview** and copy its **Public IP address**. In the VM's **Networking** page, confirm the SSH inbound rule is limited to your current public IP. You can later update that rule if your home/school IP changes.

## 3. Connect to Ubuntu with SSH

On macOS/Linux, open Terminal. On Windows, use PowerShell with the OpenSSH client.

On macOS/Linux, restrict the private key's permissions:

```bash
chmod 400 ~/Downloads/atok-student-vm.pem
```

Connect, replacing the key path, username, and VM IP:

```bash
ssh -i ~/Downloads/atok-student-vm.pem azureuser@VM_PUBLIC_IP
```

On the first connection, SSH asks whether to trust the server host key. Verify the fingerprint through Azure's VM **Run command** if this is a real deployment; do not blindly accept an unexpected fingerprint. Once connected, the prompt is running commands on Ubuntu. Type `exit` to disconnect.

Update Ubuntu and install the project requirements:

```bash
sudo apt update
sudo apt -y full-upgrade
sudo apt install -y apache2 mysql-server php libapache2-mod-php php-mysql php-curl php-mbstring php-xml
sudo systemctl enable --now apache2 mysql
```

The required PHP modules include PDO MySQL (`php-mysql`), cURL for online weather requests, mbstring, and XML/DOM parsing. Check versions:

```bash
php -v
mysql --version
sudo mysql -NBe 'SELECT VERSION();'
sudo apache2ctl configtest
```

This project requires PHP 8.1 or newer and MySQL 8.0.16 or newer. Do not continue if your installed versions do not meet those requirements.

## 4. Copy the project to the VM

Do this on **your own computer** in a second terminal, not inside the SSH session. Change to the directory that contains the `atok-mdrrm-system` project folder. Create an archive that excludes local secrets, Git data, and macOS metadata:

```bash
cd /path/to/the/project-parent-folder
COPYFILE_DISABLE=1 tar --no-xattrs -czf atok-mdrrm-system.tar.gz \
  --exclude='atok-mdrrm-system/.git' \
  --exclude='atok-mdrrm-system/config.local.php' \
  --exclude='atok-mdrrm-system/.DS_Store' \
  atok-mdrrm-system
```

The `COPYFILE_DISABLE=1` and `--no-xattrs` flags stop macOS from embedding Apple-only metadata (which prints harmless "Ignoring unknown extended header keyword" warnings on Ubuntu). If you already created an archive without them, the warnings are safe to ignore — the files still extract correctly.

Upload the archive with `scp` (replace the key and IP):

```bash
scp -i ~/Downloads/atok-student-vm.pem \
  atok-mdrrm-system.tar.gz azureuser@VM_PUBLIC_IP:/tmp/
```

Back in the SSH session, extract it:

```bash
sudo mkdir -p /var/www
sudo tar -xzf /tmp/atok-mdrrm-system.tar.gz -C /var/www
sudo rm /tmp/atok-mdrrm-system.tar.gz
sudo chown -R azureuser:www-data /var/www/atok-mdrrm-system
sudo find /var/www/atok-mdrrm-system -type d -exec chmod 750 {} +
sudo find /var/www/atok-mdrrm-system -type f -exec chmod 640 {} +
```

If you update the site by copying a new archive later, exclude `config.local.php` again and preserve the existing server-side config. Never copy a local `config.local.php` containing development credentials to the server.

## 5. Create the database and least-privilege app user

The SQL file is for a **fresh database only**. Never run it against an existing operational database. It creates the current schema and also inserts a publicly documented classroom demo login, so keep the VM closed to web traffic until Step 8.

In the SSH session, import the fresh schema using Ubuntu's local MySQL administrator account:

```bash
cd /var/www/atok-mdrrm-system
sudo mysql < database/website.sql
```

Generate a database password containing only hexadecimal characters and save it in a password manager:

```bash
openssl rand -hex 32
```

Open the MySQL console:

```bash
sudo mysql
```

At the `mysql>` prompt, replace `PASTE_THE_GENERATED_HEX_PASSWORD` with the generated value. Do not include angle brackets:

```sql
CREATE USER 'atok_app'@'localhost' IDENTIFIED BY 'PASTE_THE_GENERATED_HEX_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON atok_mdrrm_classroom.* TO 'atok_app'@'localhost';
EXIT;
```

The database listens locally. Do not add a public inbound rule for port 3306 and do not change MySQL to listen on a public interface.

## 6. Configure this project's database connection

Create the ignored, server-only config file:

```bash
nano /var/www/atok-mdrrm-system/config.local.php
```

Paste this PHP, replacing the password and base URL. Since the project will be installed at the domain root, `$baseUrl` is an empty string:

```php
<?php
$host = '127.0.0.1';
$port = 3306;
$database = 'atok_mdrrm_classroom';
$username = 'atok_app';
$password = 'PASTE_THE_GENERATED_HEX_PASSWORD';
$baseUrl = '';
$cartoApiKey = 'YOUR_HOSTNAME_RESTRICTED_CARTO_KEY';
```

The map key is optional for the application, but map tiles will not load without a valid key. Create a separate CARTO key restricted to the exact hostname you will use, for example `atok-vm.southeastasia.cloudapp.azure.com` (your full DNS name from Step 9). Do not include `https://`, paths, or ports in the hostname restrictions. This key is sent to browsers for map tiles, so it is not a server-side secret; restrict its allowed hosts and usage. Never commit it.

Save and close the editor, then restrict access to the config:

```bash
sudo chown azureuser:www-data /var/www/atok-mdrrm-system/config.local.php
sudo chmod 640 /var/www/atok-mdrrm-system/config.local.php
```

## 7. Configure Apache for the project

You need your full DNS name for the Apache virtual host. If you have not created the DNS name label yet (Step 9), use a placeholder in the file and replace it before enabling public web access.

Create a site config:

```bash
sudo nano /etc/apache2/sites-available/atok-mdrrm-system.conf
```

Paste the following and replace the example hostname with your full `DNS_LABEL.REGION.cloudapp.azure.com` name:

```apache
<VirtualHost *:80>
    ServerName atok-vm.southeastasia.cloudapp.azure.com
    DocumentRoot /var/www/atok-mdrrm-system
    DirectoryIndex index.php

    <Directory /var/www/atok-mdrrm-system>
        Options -Indexes +FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>

    <Directory /var/www/atok-mdrrm-system/database>
        Require all denied
    </Directory>
    <Directory /var/www/atok-mdrrm-system/includes>
        Require all denied
    </Directory>
    <Directory /var/www/atok-mdrrm-system/vendor>
        Require all denied
    </Directory>
    <FilesMatch "(^\.|config(\.local)?\.php$)">
        Require all denied
    </FilesMatch>

    ErrorLog ${APACHE_LOG_DIR}/atok-error.log
    CustomLog ${APACHE_LOG_DIR}/atok-access.log combined
</VirtualHost>
```

This protects the SQL setup files, internal includes, bundled PHP library code, dotfiles, and root config files from direct HTTP requests. PHP `include` statements still work because they read files locally.

Enable the site and verify Apache configuration:

```bash
sudo a2dissite 000-default.conf
sudo a2ensite atok-mdrrm-system.conf
sudo apache2ctl configtest
sudo systemctl reload apache2
```

If `configtest` does not report `Syntax OK`, fix the error before reloading. Check the service if necessary:

```bash
sudo systemctl status apache2 --no-pager
```

## 8. Replace the published demo login before exposing the site

`database/website.sql` includes a known demo credential (`mdrrmo@gmail.com` / `12345678`). **Never make the site publicly reachable with this credential unchanged.**

First, change the seeded account's name/email and require a password change. In the SSH session:

```bash
sudo mysql atok_mdrrm_classroom
```

At `mysql>`, replace the email and name:

```sql
UPDATE accounts
SET full_name = 'YOUR NAME',
    email = 'YOUR_EMAIL',
    must_change = 1,
    session_version = session_version + 1
WHERE email = 'mdrrmo@gmail.com' AND role = 'staff';
EXIT;
```

Now create an SSH tunnel from **your computer** in another terminal. Keep this terminal open:

```bash
ssh -i ~/Downloads/atok-student-vm.pem \
  -L 8080:127.0.0.1:80 azureuser@VM_PUBLIC_IP
```

While the tunnel is open, visit `http://localhost:8080` in your browser. Sign in with the email you just set and the temporary classroom password `12345678`. The forced password-change step should require you to create a strong, unique password. Sign out and sign in again to confirm it works. Keep the Azure network rule for port 80 closed to the public during this setup.

Once you have confirmed the new password, close the tunnel with Ctrl+C. The public demo password is now replaced. Do not share the new staff credentials in screenshots, code, or a class report.

## 9. Give the VM its free Azure DNS name

You do not need to buy or register anything. Azure can attach a free, stable hostname to the VM's public IP under `cloudapp.azure.com`:

1. In the Azure portal, open your VM and click its **Public IP address** (or search for **Public IP addresses** and select the one the VM uses).
2. Open **Configuration**, find **DNS name label**, and enter `DNS_LABEL` — lowercase letters, numbers, and hyphens only, for example `atok-vm`. Save.
3. Azure shows the resulting fully qualified name: `DNS_LABEL.REGION.cloudapp.azure.com`, where `REGION` is your VM's region, for example `atok-vm.southeastasia.cloudapp.azure.com`. Copy it exactly; you will use it in Step 6 (CARTO key), Step 7 (Apache `ServerName`), and Step 10.
4. Verify from your computer:

   ```bash
   nslookup atok-vm.southeastasia.cloudapp.azure.com
   ```

   The answer should be the VM's public IPv4 address.

Notes:

- The label is global per region: if another Azure customer in the same region already uses it, pick a different one.
- Renaming the label later changes the hostname, so update the CARTO key restrictions and Apache `ServerName` if you do.
- This `cloudapp.azure.com` name **cannot get a Let's Encrypt HTTPS certificate** — the certificate authorities do not issue certificates for these Microsoft-owned names. That is why this guide runs HTTP only; Step 11 explains the limits and the upgrade path.

## 10. Open the web port and enable the server firewall

Do this only after the DNS name resolves to the VM and after the demo password has been changed.

1. In Azure, open the VM's **Networking** page and make sure its SSH inbound rule for TCP port `22` has source limited to your current public IP (`YOUR_PUBLIC_IP/32`). Edit or remove any existing SSH rule that allows all sources; adding a narrow rule does not cancel a broader allow rule.
2. Add an inbound TCP rule for **HTTP port `80`** with source `Any`/Internet. Do **not** add a rule for HTTPS `443` (there is no certificate yet) and confirm there is **no** inbound rule for MySQL port `3306`.
3. In the SSH session, configure Ubuntu's firewall. Replace `YOUR_PUBLIC_IP` with your current public IP:

   ```bash
   sudo ufw allow from YOUR_PUBLIC_IP/32 to any port 22 proto tcp
   sudo ufw allow 80/tcp
   sudo ufw enable
   sudo ufw status numbered
   ```

   Keep your current SSH session open, then test a **new** SSH connection from a second terminal before closing the original. If your ISP changes your IP, update the SSH rules in Azure and UFW before reconnecting. Never leave SSH locked to an old IP without a recovery plan.
4. Open `http://DNS_LABEL.REGION.cloudapp.azure.com` in a browser. It should show the project login page. If it does not, check the DNS name label, the Azure inbound rules, UFW, and Apache logs:

   ```bash
   sudo tail -n 80 /var/log/apache2/atok-error.log
   ```

## 11. Understand the limits of HTTP, and how to add HTTPS later

Because the site runs over plain HTTP on the `cloudapp.azure.com` name:

- Everything sent to the site — including the staff sign-in password — travels unencrypted between the browser and the VM.
- Browsers display a **"Not secure"** warning next to the address. This is expected.
- The app marks session cookies `Secure` only when HTTPS is active (`includes/session.php`), so sign-in works over HTTP — but the password itself is not protected in transit.

Rules for a HTTP-only deployment:

- Use a staff password that you do **not** use anywhere else.
- Use fictional data only; never enter real resident records.
- Do not leave the VM running longer than the demonstration needs (see Step 14).

To upgrade to HTTPS later, you need a hostname that certificate authorities will issue certificates for — a purchased domain, or a free subdomain such as `yourname.duckdns.org` from [duckdns.org](https://www.duckdns.org). Once that name's DNS records point at this VM's public IP:

1. Update the Apache `ServerName`/`ServerAlias` (Step 7) and the CARTO key hostname restrictions (Step 6) to the new hostname.
2. Install Certbot and request a certificate: `sudo apt install -y certbot python3-certbot-apache`, then `sudo certbot --apache -d your.hostname`, redirecting HTTP to HTTPS when prompted.
3. Add the inbound TCP `443` rule in Azure Networking and `sudo ufw allow 443/tcp` in UFW.

## 12. Verify the deployment

Check all of these before presenting the site:

- The login page loads using `http://DNS_LABEL.REGION.cloudapp.azure.com`.
- Sign-in works with the new staff email and password; the classroom demo password no longer works.
- PHP can connect to MySQL. If it cannot, check `config.local.php`, the database name, app-user password, port `3306`, and Apache logs.
- Apache cannot serve private config or schema files directly. These should be denied:

  ```bash
  curl -I http://DNS_LABEL.REGION.cloudapp.azure.com/config.php
  curl -I http://DNS_LABEL.REGION.cloudapp.azure.com/config.local.php
  curl -I http://DNS_LABEL.REGION.cloudapp.azure.com/database/website.sql
  ```

  Expect a `403` or `404`, never a PHP source listing or SQL contents.
- `nslookup DNS_LABEL.REGION.cloudapp.azure.com` still returns the VM's static public IP.
- Maps load with the hostname-restricted CARTO key. Search, PAGASA, and Open-Meteo features need outbound internet access.
- Azure Networking has only the required inbound ports: `22` restricted to your IP, and `80` for web traffic. Ports `443` and `3306` are not open.
- Use fictional test records only. Check role permissions and the site's workflows before a class demo.

## 13. Basic maintenance and backups

Update Ubuntu regularly during a maintenance window:

```bash
sudo apt update
sudo apt -y full-upgrade
sudo systemctl status apache2 mysql --no-pager
```

Back up the database before changing the project or schema:

```bash
sudo mysqldump --single-transaction atok_mdrrm_classroom \
  > "$HOME/atok-mdrrm-$(date +%F).sql"
chmod 600 "$HOME"/atok-mdrrm-*.sql
```

Download backups to an approved, encrypted location outside the VM. Do not leave the only backup on the VM's disk. Test restoring a backup to a separate practice database before relying on it. For existing database installations, back up first and apply only the project migration that matches the current schema; never re-import `database/website.sql` over existing data.

## 14. Stop or remove the student deployment

- To pause the VM and reduce compute charges, use **Stop** in the Azure portal and confirm it is **Stopped (deallocated)**. Review current billing details for any disk or public-IP charges that continue.
- To permanently remove the class environment, back up anything you need, open the resource group, and delete it. Confirm the resource group contains only the resources you intend to remove; this is destructive.
- If you remove the VM, its public IP and DNS name label are deleted with the resource group; the `cloudapp.azure.com` name simply stops resolving. If you had pointed a purchased domain or DuckDNS subdomain at the VM, delete those records so the name does not point to an abandoned address.
- Revoke/delete the CARTO key from its provider dashboard if it is no longer needed.

## Troubleshooting

| Symptom | Checks |
|---|---|
| SSH times out | VM is running; Azure NSG permits TCP 22 from your current IP; UFW permits the same; correct public IP and username; private-key path and `chmod 400`. |
| SSH says permission denied | Use the matching `.pem` file and VM username. Do not paste the private key into a terminal command or website. |
| Site times out | Azure inbound TCP 80/443 rules, UFW, public IP, DNS, and `sudo systemctl status apache2`. |
| Domain points to the wrong host | Check `dig +short A YOUR_HOSTNAME`, the DNS name label on the public IP, the static public IP, and conflicting records. |
| DNS name label is rejected or taken | The label must be lowercase letters, numbers, and hyphens, and is unique per region; pick another one and update the CARTO key and Apache `ServerName`. |
| VM size unavailable ("NotAvailableForSubscription") | Student subscriptions cannot use every size or region. On the Size tab choose **See all sizes**, search `B`, and try another burstable size (`B2as_v2`, `B2ats_v2`, `B2s`, or the cheapest `B1s`). If all sizes are flagged, the region is restricted — change Region on the Basics tab (try East Asia, then other regions). The DNS name's region part changes with it. |
| Browser shows "Not secure" | Expected on this HTTP-only deployment; see Step 11. |
| Apache shows its default page | Confirm `atok-mdrrm-system.conf` is enabled, `000-default.conf` is disabled, `DocumentRoot` is correct, then run `sudo apache2ctl configtest` and reload Apache. |
| "Database unavailable" | Check MySQL is running, config values match the app user/database, and MySQL is still local-only. Check `/var/log/apache2/atok-error.log`. |
| Wrong site loads for the hostname | Check Apache `ServerName` matches the full `DNS_LABEL.REGION.cloudapp.azure.com` name exactly, then `sudo apache2ctl configtest` and reload. |
| Map is blank | Verify the CARTO key is valid and its hostname restrictions match the URL exactly. Browser developer tools may show rejected tile requests. |

## Official references

- [Create a Linux VM in the Azure portal](https://learn.microsoft.com/en-us/azure/virtual-machines/linux/quick-create-portal)
- [Use SSH keys to connect to Azure Linux VMs](https://learn.microsoft.com/en-us/azure/virtual-machines/linux/ssh-from-windows)
- [Azure public IP addresses](https://learn.microsoft.com/en-us/azure/virtual-network/ip-services/public-ip-addresses)
- [Azure virtual network overview](https://learn.microsoft.com/en-us/azure/virtual-network/network-overview)
- [Create a fully qualified domain name (FQDN) for a Linux VM in the Azure portal](https://learn.microsoft.com/en-us/azure/virtual-machines/linux/create-fqdn)
- [Create and manage Azure budgets](https://learn.microsoft.com/en-us/azure/cost-management-billing/costs/tutorial-acm-create-budgets)
- [Certbot instructions for Apache on Ubuntu](https://certbot.eff.org/instructions?ws=apache&os=ubuntujammy)
