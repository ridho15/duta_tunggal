# Ops — Peta kesiapan Enterprise / SaaS

Ringkasan 16 kata kunci arsitektur dan statusnya untuk Duta Tunggal ERP (29 Nov 2026).
**Siap** = ada di repo dan teruji. **Aktifkan** = ada di repo, tinggal dipasang di server. **Rencana** = butuh keputusan infrastruktur / biaya.

| Kata kunci | Status | Di mana |
|---|---|---|
| PITR (Point-in-Time Recovery) | Aktifkan | `ops/backup/restore-pitr.sh`, binlog per jam — `docs/ops/DR-PLAN.md` |
| LTR (Long-Term Retention) | Aktifkan | rotasi GFS 14 harian / 8 mingguan / 24 bulanan / 10 tahunan + offsite rclone |
| DR Plan | Siap | `docs/ops/DR-PLAN.md` (RPO ≤ 1 jam, RTO ≤ 4 jam, 3 skenario, peran) |
| DR Exercise | Aktifkan | `ops/backup/verify-restore.sh` bulanan otomatis + latihan manual 3 bulanan |
| Observability | Siap (opsional) | `/api/ops/health`, kode error ↔ log, detak scheduler — `docs/ops/OBSERVABILITY.md` |
| CI/CD | Siap (CI) | `.github/workflows/{tests,lint,security}.yml`; deploy tetap manual & terjadwal (`docs/production-deployment.md`) |
| Security Test | Siap | `security.yml` (composer/npm audit, gitleaks), `ops:security-check`, test akses per peran |
| Secret Management | Siap + tindakan server | file contoh tanpa secret, gitleaks; rotasi & password manager — `docs/ops/SECURITY-BASELINE.md` §5 |
| Anti Malware | Aktifkan | `ops:security-check` (web shell di unggahan) + ClamAV opsional |
| WAF | Rencana | Cloudflare di depan domain — `SECURITY-BASELINE.md` §3 |
| Zero Trust | Sebagian | cek akses per request (sudah); SSH kunci + tunnel, DB tanpa port publik, 2FA — §4 |
| Containerization | Siap | `Dockerfile`, `docker-compose.duta-tunggal.yml` (sudah dipakai) |
| IaC (Infrastructure as Code) | Sebagian | docker-compose + skrip ops + crontab di repo; provisioning server (Ansible/Terraform) tahap berikutnya |
| Redundancy | Rencana | salinan backup offsite (siap); replika MySQL / server kedua butuh server tambahan |
| Failover | Rencana | prosedur manual di DR-PLAN skenario B/C; failover otomatis butuh replika + load balancer |
| Fault Tolerant | Sebagian | healthcheck + `restart: unless-stopped` di Docker, transaksi DB atomik, error terkode; HA penuh butuh redundancy |

## Urutan pemasangan yang disarankan (tanpa downtime)

1. Deploy kode seperti biasa (`git pull`, `composer install --no-dev`, `php artisan migrate`, `npm run build`, `php artisan optimize:clear`).
2. `php artisan ops:security-check` → perbaiki FAIL (APP_DEBUG, password, izin `.env`).
3. Backup: `backup.env`, jalankan `backup.sh` + `verify-restore.sh` sekali, pasang cron, isi `RCLONE_REMOTE`.
4. Monitor: isi `HEALTH_TOKEN` + status file, daftarkan ke Uptime Kuma / UptimeRobot.
5. Jendela pemeliharaan malam: tutup port MySQL publik, Cloudflare WAF, SSH lewat tunnel.
