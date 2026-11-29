# Observability — Health, Log, Alarm

## 1. Endpoint

| Endpoint | Untuk | Isi |
|---|---|---|
| `GET /up` | load balancer / Docker healthcheck | 200 bila aplikasi hidup (bawaan Laravel, sudah dipakai `docker-compose`) |
| `GET /api/ops/health` + header `Authorization: Bearer <HEALTH_TOKEN>` | uptime monitor / dashboard | JSON per cek: `database`, `cache`, `disk`, `queue` (job gagal 24 jam), `scheduler` (detak cron), `backup` (umur `LAST_SUCCESS`), `dr_test` (umur `LAST_DR_TEST`). HTTP 503 bila ada `fail` |

`HEALTH_TOKEN` kosong → endpoint 404 (mati). Buat token: `openssl rand -hex 24`. Contoh:

```bash
curl -s -H "Authorization: Bearer $HEALTH_TOKEN" https://<domain>/api/ops/health
```

Ambang di `config/ops.php` (`BACKUP_MAX_AGE_HOURS`=26, `DR_TEST_MAX_AGE_DAYS`=35, `DISK_MIN_FREE_PERCENT`=10, `SCHEDULER_MAX_AGE_MINUTES`=5).

## 2. Monitor & alarm (gratis)

- **Uptime Kuma** (self-host) atau **UptimeRobot / Better Stack**: monitor HTTP ke `/api/ops/health` dengan header token,
  alarm bila status ≠ 200 → Telegram/WA/email.
- Backup gagal → `ALERT_WEBHOOK` di `ops/backup/backup.env`.
- `ops:security-check` harian → exit code 1 kirim alarm.

## 3. Log

- Log aplikasi: `storage/logs/laravel*.log`. Error 500 tampil ke user sebagai kode (mis. `SJ-500-7KQ2`) yang sama dengan `error_ref` di log,
  sehingga laporan user bisa dicari langsung: `grep 7KQ2 storage/logs/laravel*.log`.
- Rekomendasi produksi: `LOG_CHANNEL=daily`, `LOG_DAILY_DAYS=30`, `LOG_LEVEL=warning`.
- Profil request lambat: `PERF_PROFILE=true` sementara saat investigasi (`config/perf.php`).
- Terpusat (opsional, tahap berikutnya): Grafana Loki / Better Stack Logs mengambil `storage/logs` + log Docker.

## 4. Scheduler

Detak scheduler (`ops-scheduler-heartbeat`) ditulis tiap menit oleh `php artisan schedule:run`. Pastikan cron server:

```
* * * * * cd /var/www/duta_tunggal && php artisan schedule:run >> /dev/null 2>&1
```
