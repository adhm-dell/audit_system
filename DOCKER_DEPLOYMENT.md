# تجهيز وتشغيل نظام الخزنة في الإنتاج (Docker + PostgreSQL + Redis)

## مكونات الـ Stack (6 Containers)
1. **`web` (Nginx 1.27 Alpine)**: يخدم الملفات الثابتة ويمرّر طلبات PHP إلى `app` (مهيأ للعمل خلف `fr3on-reverse-proxy` أو Cloudflare مع `TrustProxies`).
2. **`app` (PHP 8.4 FPM Alpine)**: يشغّل تطبيق Laravel 13 + Filament 3، وينفّذ migrations و seeders وتحديث الكاش عند البدء، ويحتوي على `postgresql17-client` (`pg_dump` / `pg_restore` / `psql`).
3. **`postgres` (PostgreSQL 17 Alpine)**: قاعدة البيانات الأساسية مع Volume دائم (`postgres_data`).
4. **`redis` (Redis 7 Alpine)**: لإدارة الـ Cache والـ Sessions والـ Queue مع Volume دائم (`redis_data`).
5. **`worker`**: يعالج الـ Queue Jobs (`php artisan queue:work`).
6. **`scheduler`**: يشغّل المهام المجدولة (`php artisan schedule:work`) بما فيها النسخ الاحتياطي التلقائي حسب الإعدادات داخل النظام، وفحص الأقساط المتأخرة، والتنبيهات.

---

## التشغيل على الـ VPS مع `fr3on-reverse-proxy` (الخيار الموصى به)

### 1. تجهيز ملف البيئة
```bash
cp .env.docker.example .env.docker
nano .env.docker
```

تأكد من تحديث القيم السرية:
- `APP_KEY` (أو توليد جديد عبر `php artisan key:generate --show`)
- `DB_PASSWORD` و`REDIS_PASSWORD`
- `APP_URL=https://audit.fr3onfit.com` (أو السبدومين الذي اخترته)
- `SESSION_SECURE_COOKIE=true`

### 2. تحديث وإعادة تشغيل `reverse-proxy`
أضف A Record في Cloudflare لـ `audit.fr3onfit.com` (Proxied) يشاور على IP الـ VPS، ثم على الـ VPS:
```bash
cd /var/www/reverse-proxy
git pull origin main
./deploy.sh
```

### 3. تشغيل مشروع الـ Audit
```bash
cd /var/www/audit-system
chmod +x deploy.sh
./deploy.sh
```
أو مباشرةً:
```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml --env-file .env.docker up -d --build
```

> عند استخدام `docker-compose.prod.yml` يتم ربط `fr3on_audit-web` بشبكة `fr3on-proxy-net` بدون فتح أي بورت على الـ Host.

---

## التشغيل المستقل محلياً أو على بورت مخصص (بدون Reverse Proxy)
عند تشغيل الأمر العادي بدون `-f` يتم تحميل `docker-compose.override.yml` تلقائياً وفتح بورت `${APP_HTTP_PORT:-8080}`:
```bash
docker compose up -d --build
```
*(مع ضبط `SESSION_SECURE_COOKIE=false` و`APP_URL=http://localhost:8080` في حالة HTTP)*

---

## نقل البيانات من SQLite الحالية إلى PostgreSQL (اختياري)
```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml cp database/database.sqlite app:/tmp/source.sqlite
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec -u www-data app php artisan db:import-sqlite --path=/tmp/source.sqlite --fresh
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app rm -f /tmp/source.sqlite
```

---

## نظام النسخ الاحتياطي التلقائي وإعداده من داخل النظام
- من القائمة الجانبية: **الإدارة ← إدارة قاعدة البيانات والنسخ** (متاح لصلاحية `owner_admin` فقط).
- يمكنك التحكم في التفعيل، التكرار (كل ساعة / 6 ساعات / 12 ساعة / يومياً / أسبوعياً / شهرياً)، الوقت/اليوم، مدة الاحتفاظ، وإنشاء/تحميل/استعادة/حذف النسخ (`.dump`, `.sql`, `.sql.gz`).
- كما يمكنك إنشاء نسخة احتياطية يدوياً من سطر الأوامر:
  ```bash
  docker compose -f docker-compose.yml -f docker-compose.prod.yml exec -u www-data app php artisan backup:database
  ```

---

## ملاحظة أمنية مهمة
بعد أول تسجيل دخول بحساب المدير الافتراضي (`admin@admin.com`)، تأكد من تغيير كلمة المرور فوراً من صفحة **المستخدمون** في لوحة التحكم.
