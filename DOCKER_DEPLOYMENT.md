# تجهيز وتشغيل نظام الخزنة في الإنتاج (Docker + PostgreSQL + Redis)

## مكونات الـ Stack (6 Containers)
1. **`web` (Nginx 1.27 Alpine)**: يخدم الملفات الثابتة ويمرّر طلبات PHP إلى `app` على بورت `${APP_HTTP_PORT:-8080}` (مهيأ للعمل خلف Reverse Proxy أو Cloudflare مع `TrustProxies`).
2. **`app` (PHP 8.4 FPM Alpine)**: يشغّل تطبيق Laravel 13 + Filament 3، وينفّذ migrations و seeders وتحديث الكاش عند البدء، ويحتوي على `postgresql17-client` (`pg_dump` / `pg_restore` / `psql`).
3. **`postgres` (PostgreSQL 17 Alpine)**: قاعدة البيانات الأساسية مع Volume دائم (`postgres_data`).
4. **`redis` (Redis 7 Alpine)**: لإدارة الـ Cache والـ Sessions والـ Queue مع Volume دائم (`redis_data`).
5. **`worker`**: يعالج الـ Queue Jobs (`php artisan queue:work`).
6. **`scheduler`**: يشغّل المهام المجدولة (`php artisan schedule:work`) بما فيها النسخ الاحتياطي التلقائي حسب الإعدادات داخل النظام، وفحص الأقساط المتأخرة، والتنبيهات.

---

## خطوات التشغيل للإنتاج

### 1. تجهيز ملف البيئة
انسخ ملف المثال وعدّل القيم السرية (`APP_KEY`, `DB_PASSWORD`, `REDIS_PASSWORD`, `APP_URL`):

```bash
cp .env.docker.example .env.docker
```

> **ملاحظة مهمة للـ HTTPS / Cloudflare / Reverse Proxy:**
> - اضبط `APP_URL=https://your-domain.com`
> - اضبط `SESSION_SECURE_COOKIE=true`

### 2. بناء وتشغيل الحاويات
```bash
docker compose --env-file .env.docker up -d --build
```

أو باستخدام ملف `.env` الافتراضي:
```bash
docker compose up -d --build
```

### 3. متابعة الحالة والسجلات
```bash
docker compose ps
docker compose logs -f app web scheduler worker
```

---

## نقل البيانات من SQLite الحالية إلى PostgreSQL (اختياري)
إذا كانت لديك بيانات حالية في `database/database.sqlite` وتريد نقلها إلى PostgreSQL بعد تشغيل الحاويات:

```bash
docker compose cp database/database.sqlite app:/tmp/source.sqlite
docker compose exec app php artisan db:import-sqlite --path=/tmp/source.sqlite --fresh
docker compose exec app rm -f /tmp/source.sqlite
```

---

## نظام النسخ الاحتياطي التلقائي وإعداده من داخل النظام
- من القائمة الجانبية: **الإدارة ← إدارة قاعدة البيانات والنسخ** (متاح لصلاحية `owner_admin` فقط).
- يمكنك من داخل الواجهة:
  - تفعيل أو إيقاف النسخ الاحتياطي التلقائي.
  - اختيار التكرار: كل ساعة / كل 6 ساعات / كل 12 ساعة / يومياً / أسبوعياً / شهرياً + تحديد الوقت واليوم.
  - تحديد مدة الاحتفاظ بالأيام والحد الأقصى لعدد النسخ المحفوظة.
  - إنشاء نسخة احتياطية فورية (`.dump`)، تحميلها، استعادة نسخة من الجدول أو من ملف مرفوع (`.dump`, `.sql`, `.sql.gz`)، أو حذف النسخ القديمة.
- كما يمكنك تشغيل نسخة احتياطية يدوياً من سطر الأوامر:
  ```bash
  docker compose exec app php artisan backup:database
  ```

---

## ملاحظة أمنية مهمة
بعد أول تسجيل دخول بحساب المدير الافتراضي (`admin@admin.com`)، تأكد من تغيير كلمة المرور فوراً من صفحة **المستخدمون** في لوحة التحكم، لأن نظام الصلاحيات (`owner_admin` / `accountant` / `viewer`) أصبح مفعّلاً بالكامل في الإنتاج.
