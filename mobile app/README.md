# Masar ERP — تطبيق الموبايل

مشروع Flutter في `masar_erp/`، والخطة الكاملة والـ APIs في [PLAN.md](PLAN.md).

## التشغيل

```bash
export PATH=/opt/flutter/bin:$PATH      # أو مكان Flutter عندك (3.50+)
cd "mobile app/masar_erp"
flutter pub get
flutter run --dart-define=API_BASE_URL=https://your-server.example.com
```

من غير `API_BASE_URL` التطبيق بيسأل عن عنوان السيرفر في شاشة الدخول.
الدخول بنفس اسم المستخدم وكلمة السر بتوع البوابة، وكل صلاحية وفرع زي البوابة بالظبط.

## البناء

```bash
flutter build apk --release --dart-define=API_BASE_URL=https://your-server.example.com
flutter build ipa --release --dart-define=API_BASE_URL=https://your-server.example.com
```

## الفحص

```bash
flutter analyze
flutter test
```

وفي الـ Laravel: `vendor/bin/phpunit tests/Feature/Api`.

للتجربة في المتصفح على نفس السيرفر (من غير CORS):

```bash
flutter build web --no-web-resources-cdn --base-href /mobile-preview/ --dart-define=API_BASE_URL=http://127.0.0.1:8765
cp -r build/web ../../public/mobile-preview   # متجاهلة في git
```

صفحات البوابة اللي ملهاش شاشة أصلية بتفتح جوه التطبيق (WebView) برابط دخول لمرة واحدة؛ على الويب بتفتح في تاب جديد.
