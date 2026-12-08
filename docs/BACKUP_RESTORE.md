# النسخ الاحتياطي والاسترجاع

## فين بتتحفظ النسخ

- `storage/app/backups/POS/<تاريخ-ووقت>.zip` (الـ disk اسمه `backups` في `config/filesystems.php`).
- المكان ده **برة** `public/`، فمحدش يقدر ينزّلها من المتصفح. التنزيل بيتم بس من صفحة **النسخ الاحتياطي** (`/backup`)، ودي متاحة بس لليوزرز اللي أساميهم في `ADMINISTRATOR_USERNAMES` في الـ `.env`.
- كل نسخة فيها: dump كامل لقاعدة البيانات + ملف `.env` + فولدر `public/uploads`.
- ممكن تغيّر مكان الحفظ بـ `BACKUP_DISK` في الـ `.env` (مثلاً `s3`). **متحطش `local`**: ده `public/uploads` واللي فيه بيتنزل لأي حد.

## الجدولة

على أي سيرفر شغال (`APP_ENV` مش `local` ولا `testing` ولا `demo`):

| الأمر | الميعاد |
|---|---|
| `backup:clean` (يمسح القديم حسب `config/backup.php` → `cleanup`) | كل يوم 23:40 |
| `backup:run` | كل يوم 23:50 |

لازم الـ cron بتاع Laravel يبقى شغال على السيرفر:

```bash
* * * * * cd /path/to/pos-system && php artisan schedule:run >> /dev/null 2>&1
```

وللتأكد:

```bash
php artisan schedule:list
```

## الاسترجاع

1. نزّل النسخة من صفحة `/backup` (أو انسخها من `storage/app/backups/POS/`).
2. فك الضغط:

   ```bash
   unzip 2026-12-08-23-50-02.zip -d restore
   ```

3. اعمل قاعدة بيانات جديدة واستورد الـ dump. **جرّب على قاعدة جديدة الأول**، مش على القاعدة الشغالة:

   ```bash
   mysql -u root -p -e "create database pos_restore"
   mysql -u root -p pos_restore < restore/db-dumps/mysql-<اسم القاعدة>.sql
   ```

4. قارن عدد الصفوف في جداول أساسية (`business`, `transactions`, `products`, `contacts`) بين القاعدتين.
5. لما تتأكد، وجّه الـ `.env` على القاعدة المسترجعة (`DB_DATABASE=pos_restore`) أو استورد على القاعدة الأصلية بعد ما تاخد نسخة منها.
6. لو محتاج الملفات المرفوعة: انسخ `restore/<المسار>/public/uploads` مكان `public/uploads`.
7. شغّل `php artisan migrate` عشان أي migrations اتضافت بعد ميعاد النسخة.

اتجرب الكلام ده على نسخة حقيقية (8 ديسمبر 2026): كل الجداول رجعت بنفس عدد الصفوف، والسيستم اشتغل عادي على القاعدة المسترجعة.
