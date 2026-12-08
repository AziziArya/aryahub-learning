# AryaHub Learning — راهنمای Claude Code

این یک پروژهٔ **موجود** است. از صفر نساز، چیزی را بازنویسی نکن، فایل موجود را دوباره نساز.
با مالک پروژه **فارسی** صحبت کن. کد، نام فایل‌ها و identifierها انگلیسی بمانند.

## اولویت منابع (هنگام تضاد)
1. کد واقعی در همین ریپو و `git log`
2. `docs/spec/platform.txt` (محصول مورد نظر)
3. `docs/spec/BUILD_INSTRUCTIONS.md` (تاریخی؛ عبارت «از صفر بساز» منسوخ است)
4. `HANDOFF.md`, `CURRENT_STATUS.md`, `README.md`, `BACKUP_MANIFEST.md`, `PROJECT_TREE.txt`:
   **قدیمی‌اند** (مربوط به پایان Wave 1، «۱۶۵ تست»، «فرانت‌اند نیست»). به آن‌ها اعتماد نکن.

## تکنولوژی
- PHP ساده، mysqli، MariaDB، autoloader PSR-4 سفارشی. **بدون Composer، framework، Node در runtime، Redis.**
- هدف استقرار: cPanel اشتراکی، PHP 8.4.x، MariaDB 11.4.x، بدون SSH.
- فرانت‌اند: vanilla JS با ES module، hash routing، فارسی و RTL، فونت Vazirmatn.
  CSP اجازهٔ inline script و style نمی‌دهد: JS و CSS فقط فایل جدا زیر `public/assets/`.
- سمت سرور مرجع است: امتیازدهی، XP، نقش‌ها و مالکیت داده فقط در سرور.

## قوانین سخت (نقض‌ناپذیر)
- دیتابیس `aryahubi_comments` را **هرگز** لمس نکن (migrate، reset، drop، seed، query).
  `Config` و test runner هم آن را رد می‌کنند.
- هیچ secret، رمز، توکن یا `config/config.php` واقعی وارد ریپو یا خروجی نشود.
  فایل‌های `.env*`, `*.zip`, `*.bak` در `.gitignore` هستند.
- هیچ چیز را «تمام»، «تست‌شده» یا «production-ready» نگو مگر با خروجی واقعی.
  عدد test را فقط از اجرای واقعی یا CI گزارش کن؛ در غیر این صورت بنویس **UNKNOWN**.
- **بدون تأیید صریح مالک:** commit، push، migration جدید، تغییر CI، تغییر `.htaccess`، تغییر config، ZIP.
- migration اعمال‌شده را ویرایش نکن؛ فایل شمارهٔ بعدی بساز. بعد از هر تغییر migration:
  `php bin/build-schema-dump.php` (تست stale بودن dump وجود دارد).
- تست را برای سبز شدن CI ضعیف یا حذف نکن. اگر failure از tooling است، با باگ محصول قاطی نکن.
- قرارداد API (route، status code، شکل پاسخ) را بی‌دلیل عوض نکن؛ اول callerها و تست‌ها را بخوان.
- **جدول قرارداد صفحه‌های ادمین:** هر تغییر در `public/assets/js/pages/admin/*.js` که درخواست یا کلید پاسخ را عوض کند، در **همان commit** ردیف آن صفحه را در `CONTRACT` در `tests/AdminContractTest.php` به‌روز کند: درخواست‌ها، مسیر کلیدها و تکه‌های JS. صفحهٔ ادمین تازه بدون ردیف (یا دلیل در `NOT_JSON_PAGES`) تست را قرمز می‌کند.
- سیاست کار: بررسی ← کوچک‌ترین scope ← پیاده‌سازی ← تست ← گزارش دقیق ← **توقف** (checkpoint به checkpoint).

## وضعیت (از `git log`؛ آخرین HEAD شناخته‌شده `123bf64` = B4.7)
- B1 تا B3: تست و سخت‌سازی Community/Feedback/QuizEngine، moderation، `GET /api/admin/{audit,security-events,analytics/overview}`. مبنای B3: `33918a2`.
- B4.1 تا B4.7: فرانت‌اند فارسی (shell، student، quiz player، workspace، community/gamification، admin، hardening).
- CI: دو matrix: PHP 8.3 + MariaDB 10.11 و PHP 8.4 + MariaDB 11.4 (`.github/workflows/tests.yml`).
  **نتیجهٔ CI برای B4.1 تا B4.7 هنوز به Claude گزارش نشده = UNKNOWN.** اول وضعیت واقعی را بررسی کن.
- اجرای تست: `php tests/run.php [Filter]` با `TEST_DB_HOST TEST_DB_PORT TEST_DB_NAME TEST_SCRATCH_DB TEST_DB_USER TEST_DB_PASS`
  (دو دیتابیس خالی که نامشان `test` دارد؛ suite همهٔ جدول‌هایشان را drop می‌کند).
  PHP warning، notice و deprecation شکست حساب می‌شوند.

- 0.5.2 و 0.6.0 (بعد از `62a61fb`): رفع خروجی خالی export، هدایت `SESSION_REPLACED` به صفحهٔ ورود، و طراحی تازه (`docs/DESIGN_SYSTEM.md`، وضعیت هر صفحه همان‌جاست). تست محلی: 327 تست، 326 موفق، 1 رد‌شده (PHP 8.3.37 و 8.4.28)؛ CI و هاست = **UNKNOWN**.

## شکاف‌های شناخته‌شده (قبل از ادعای تمام‌شدن)
- رفع export روی هاست تأیید نشده و علت قطعی خروجی خالی معلوم نیست.
- صفحه‌های «پیشنهادی» در `docs/DESIGN_SYSTEM.md` و متن شفافیت داده منتظر تأیید مالک‌اند.
- فونت Vazirmatn v33.003 (variable) و `OFL.txt` در `public/assets/fonts/` است و هنوز روی هاست بررسی نشده.
- Export دیتاست (B5.1، D1، D3): `GET /api/admin/export/{dataset}` و `docs/analytics/dataset-dictionary.md`. D1 (`items`، ستون‌های `attempt_number` و `display_order`) و D3 (`answer_events`، کد ثبت زمان روی سؤال) در `5191f64` مستقر شده‌اند؛ migration 010 اجرا نشده و یک خروجی واقعی روی هاست هنوز گزارش نشده. D2 (رضایت درون برنامه) لغو شد: مالک رضایت را بیرون از برنامه مدیریت می‌کند؛ migration، کارت رضایت و فیلتر رضایت در export ساخته نمی‌شود.
- Seed data (دانش‌آموز، ادمین، quiz، تلاش، task) نیست.
- آپلود فایل منابع در 0.8.0 ساخته شد (روی هاست تأییدنشده). AI quiz generation درون سایت (باید config-driven باشد، بدون خروجی جعلی): شروع نشده.
- آمار پیشرفتهٔ ادمین (retention، فعالیت دورهٔ آزمون) فقط تا `analytics/overview`.
- تست JS فقط دو چیز را پوشش می‌دهد: job `js-syntax` در CI (نحو هر ES module) و `tests/AdminContractTest.php` (کلیدهایی که صفحه‌های ادمین می‌خوانند، به‌صورت ایستا و با درخواست واقعی). صفحه‌های دانش‌آموزی قرارداد ندارند و تست رفتاری مرورگر هم نیست. `tests/FrontendTextKeysTest.php` هر `fa.<گروه>.<کلید>` را با `core/fa.js` می‌سنجد (در 0.3.5 نبودِ `fa.quiz` پنج صفحهٔ آزمون را هنگام لود خراب کرده بود)؛ بارگذاری واقعی ماژول‌ها با Node در CI **پیشنهاد است و انجام نشده**.
- مستندات قدیمی‌اند (تعداد تست، `docs/testing/README.md`، `docs/database/schema.md` بدون 009، `docs/analytics/events.md`).
- نام نمایشی برند «AryaHub» است (تصمیم مالک، ۲۰۲۶-۱۲-۰۸)؛ عنوان صفحه «AryaHub Learning».
- `app_url` در config هاست apex است (بدون www؛ اسنپ‌شات ۲۰۲۶-۱۲-۰۵). اگر سایت از www هم باز شود، درخواست‌های POST با Origin رد می‌شوند. این روی هاست تأیید نشده.
- `/learning` با پروژهٔ ریشه هم‌origin است (ریسک در `docs/deployment/README.md` ثبت شده).
- جداول موجود ولی بدون استفاده یا ناقص: بررسی کن پیش از فرض.

## استقرار (هدف نهایی)
Claude Code فقط به GitHub دسترسی دارد، نه هاست. خروجی هر مرحله باید طوری باشد که مالک بتواند:
۱) پوشه‌های لازم را روی cPanel آپلود کند، ۲) `/setup` را باز کند (token در config)، ۳) ادمین اول را بسازد،
۴) cron را برای `bin/cron.php` تنظیم کند. راهنمای `docs/deployment/README.md` را با هر تغییر واقعی هماهنگ نگه دار.
اگر چیزی به هاست واقعی بستگی دارد، آن را «تأییدنشده روی هاست» علامت بزن؛ سازگاری sandbox یا CI به معنی سازگاری cPanel نیست.

### چیدمان هاست (قطعی)
- آدرس نهایی: `https://aryahub.ir/learning` (بدون ساب‌دامنه). ریشهٔ `aryahub.ir` پروژهٔ دیگری است: دست نزن.
- `public/` ← `public_html/learning/`. پروژهٔ خصوصی ← `public_html/AryaHubPrivate/`. انتقالش به بیرون از `public_html` مرحلهٔ بعدی است.
- base path از `SCRIPT_NAME` می‌آید (`Request::basePathFrom`). برنامه باید هم زیر `/learning` و هم در ریشه (base خالی) کار کند.
- `app_url` فقط scheme و host است. کوکی `Path=/` می‌ماند، چون `__Host-` این را لازم دارد.
- `learning/root.php` فقط روی هاست است (نمونه: `public/root.php.example`). روی هاست هیچ فایلی دستی ویرایش نشود.

### قانون «لیست آپلود» (اجباری)
هر checkpoint که چیزی برای هاست عوض کند، در پایان گزارش یک لیست آپلود دقیق بدهد:
- مبنا: `git diff --name-status <آخرین commit مستقرشده>..HEAD`. فقط فایل‌های runtime، نه `tests/` و `docs/`.
- هر فایل: مسیر در ریپو ← مسیر مقصد روی هاست (`learning/...` یا `AryaHubPrivate/...`) و اینکه جدید است یا جایگزین.
- آیا چیزی در دیتابیس باید اجرا شود (migration) و دقیقاً چطور. اگر نه، بنویس «هیچ».
- فایل‌هایی که روی هاست باید حذف شوند.
- بعد از آنکه مالک استقرار را تأیید کرد، «آخرین commit مستقرشده» پایین همین بخش به‌روز شود.

### قانون «اسنپ‌شات هاست» (دائمی)
وقتی مالک بگوید «آماده آپلود» یا «اسنپ‌شات را به‌روز کن»، این دو پوشه را به‌روز کن و بستهٔ zip را بساز (ساختار تودرتو عوض نشود):
- `C:\Users\Administrator\Downloads\host-snapshot\learning\learning`: وب‌روت، از `public/`.
- `C:\Users\Administrator\Downloads\host-snapshot\AryaHubPrivate\AryaHubPrivate`: پوشهٔ خصوصی، از `app/`، `templates/`، `bin/`، `database/` و `.htaccess` ریشه.

قوانین:
- فقط از HEAD که CI برایش سبز شده، بایت‌به‌بایت (`git cat-file blob`). اگر working tree تغییر commitنشده دارد یا سبز بودن CI معلوم نیست: **توقف و پرسش**.
- فقط فایل‌های `git diff --name-status <آخرین مستقرشده>..HEAD`، نه همه چیز. فایلی که در مخزن حذف شده، از اسنپ‌شات هم حذف شود. `database/` فقط اگر در diff باشد.
- قبل از بازنویسی، نسخهٔ قبلی همان فایل‌ها را در `C:\Users\Administrator\Downloads\host-snapshot-backup\<commit کوتاه>` کپی کن (بیرون از مخزن).
- `config/config.php` و `storage/` را دست نزن، نخوان و چاپ نکن. `learning/root.php` روی هاست هست و باید بماند.
- این‌ها را وارد اسنپ‌شات نکن: `tests/`، `docs/`، `CLAUDE.md`، `.gitignore`، `*.bak`، `*.zip`، `root.php.example`، `B*-MANIFEST*` و هر چیز داخل `.git`.
- بعد از کپی، `git hash-object` هر فایل مدیریت‌شده را با blob در HEAD مقایسه کن و نتیجه را گزارش کن.
- zip را فقط بعد از «آماده آپلود» و سبز بودن CI بساز. **همیشه با `tools/build-deploy-zip.py`** (Python stdlib)، نه دستی، نه `Compress-Archive`:
  - `python tools/build-deploy-zip.py update <پوشه> [ref]`: به‌روزرسانی عادی. خروجی **یک** فایل `aryahub-update.zip` است با دو پوشهٔ سطح‌بالای `learning/` و `AryaHubPrivate/`، بدون `root.php`، `config/` و `storage/` (اسکریپت اگر یکی از این‌ها در بسته باشد با خطا متوقف می‌شود). Extract در `public_html` فایل‌های هر دو پوشه را جایگزین می‌کند و فایل‌های مخصوص هاست را دست نمی‌زند. فقط در خود `public_html` Extract شود (ریسک جای اشتباه: `docs/deployment/README.md`).
  - `python tools/build-deploy-zip.py full <پوشه>`: فقط برای نصب اول یا بازیابی. خروجی `aryahub-full.zip` است، با `learning/root.php`، یک `config/config.php` **جای‌نگهدار** و اسکلت `storage/`. روی هاست سالم Extract نشود، چون `config.php` واقعی را بازنویسی می‌کند.
  - اسکریپت فقط فایل‌های commit‌شدهٔ ref (پیش‌فرض HEAD) را برمی‌دارد. entry پوشه نمی‌سازد، مسیرها با `/` هستند، mode صریح است (0644؛ `root.php` و `config.php` 0640؛ هیچ 666/777/000)، و zip موجود را بازنویسی نمی‌کند.
  - zip را دوباره می‌خواند و مسیر، mode و برابری بایتی با blobها را چک می‌کند؛ هر مشکلی آن را با خطا متوقف می‌کند.
  - خروجی در `C:\Users\Administrator\Downloads\ready-to-upload\<commit کوتاه>\` است، و برای FULL در `...\full\`.
  - **پیش از تحویل هر بسته گزارش بده:** تعداد entry (کل و برای هر پوشهٔ سطح‌بالا)، خلاصهٔ mode‌ها، نبود backslash، وجود یا نبود `root.php`، `config/` و `storage/`، تعداد `.htaccess`، و برابری hash با ref.
- گزارش: کدام فایل‌ها جدید، جایگزین یا حذف شدند، مسیر zip، و این خط: «حالا `aryahub-update.zip` را در خود public_html آپلود و Extract کن (نه داخل learning یا AryaHubPrivate)؛ هیچ پوشه‌ای را پاک نکن».
- hash مستقرشده را فقط بعد از تأیید مالک در همین فایل ثبت کن.

**آخرین commit مستقرشده:** `10485ce` (نسخهٔ 0.8.1: 0.7.0، ورود محتوا و آپلود فایل در 0.8.0، درس با هر نام در 0.8.1؛ اعلام مالک ۲۰۲۶-۱۲-۰۸: مستقر شده و درست کار می‌کند).
اجرای migrationهای 010 تا 017 روی هاست جداگانه به Claude گزارش نشده = **UNKNOWN** (راهنما: `docs/deployment/migrations.md`).
قبلی‌ها: `014b7be` (0.6.0)، `62a61fb` (0.5.1)، `2f341fb` (0.4.0)، `ae042ca` (0.3.6)، `5191f64` (0.3.5)، `92fcb23` (0.3.4)، `e979ff5` (بستهٔ FULL)، `5ffbed6` (بستهٔ بازیابی)، `2bedeed`، `52bf220` (B4.8).
هیچ فایلی روی هاست دستی ویرایش نشده است (طبق آخرین گزارش مالک).
فایل‌های مخصوص هاست: `learning/root.php` و `AryaHubPrivate/config/config.php` (هر دو از بستهٔ FULL؛ `config.php` را مالک پر کرده)، به‌علاوهٔ محتوای `AryaHubPrivate/storage/`.
مبنای لیست آپلود بعدی: `git diff --name-status 10485ce..HEAD`. به‌روزرسانی‌ها فقط با بستهٔ UPDATE (`aryahub-update.zip`) انجام شوند.

## کار چندفازی 0.7.0
انجام شد (فازهای A تا J؛ K عمداً انجام نشد). جزئیات و موارد تأییدنشده در `docs/WORK_STATE.md`.
تست محلی: 378 تست، 377 موفق، 1 رد‌شده (PHP 8.3.37 و 8.4.28)، `node --test tests/js/*.mjs` برابر 20 موفق (در CI نیست)؛ CI و هاست = **UNKNOWN**.
قابلیت‌های وابسته به migrationهای 012 تا 016 تا اجرای آن‌ها خاموش‌اند (`docs/deployment/migrations.md`).

## 0.8.0 (ورود راحت محتوا توسط ادمین)
آپلود فایل (migration 017)، ورود دسته‌ای و تغییر گروهی. دانش‌آموز چیزی آپلود نمی‌کند. تست محلی: 388 تست، 387 موفق، 1 رد‌شده (PHP 8.3.37 و 8.4.28)، `node --test` برابر 23؛ CI و هاست = **UNKNOWN**. `bin/backup.php` فایل‌های آپلودشده را پشتیبان نمی‌گیرد.
0.8.1: درس و موضوع با هر نامی پذیرفته و خودکار ساخته می‌شوند (`SubjectDirectory`)، ادغام درس‌ها؛ بدون migration. تست محلی: 392 تست، 391 موفق، 1 رد‌شده، `node --test` برابر 25.

## 0.9.0 (اتاق مطالعه)
سه مرحله؛ بعد از هر مرحله commit، zip و گزارش و سپس توقف تا تأیید مالک (`docs/WORK_STATE.md`). مرحلهٔ A ساخته شد (`#/study`، migration 018). تست محلی A: 397 تست، 396 موفق، 1 رد‌شده، `node --test` برابر 28؛ CI و هاست = **UNKNOWN**. مرحلهٔ B ساخته شد (صحنه‌ها، میکسر صدا، باغ، دکمهٔ امتحان زنگ؛ migration 019): 400 تست، 399 موفق، 1 رد‌شده، `node --test` برابر 32. اصلاح تجربه (ورودی در منو، کارت خانه، پنل‌ها، رفع «null»): 402 تست، 401 موفق، 1 رد‌شده، `node --test` برابر 33. مرحلهٔ C ساخته شد (مأموریت، زنجیرهٔ سپردار، جایزهٔ سطح، آمار و نقشهٔ سال، «با هم مطالعه می‌کنیم»، کارت هفته؛ migration 020): 410 تست، 409 موفق، 1 رد‌شده، `node --test` برابر 36؛ منتظر تأیید مالک، push و استقرار توسط خود مالک. CI و هاست = **UNKNOWN**. راهنمای 018 تا 020: `docs/deployment/migrations.md`.
بعد از C (تأیید شد): bidi، پاک‌سازی بدون cron، باز بودن قفل‌ها برای ادمین، نام نمایشی AryaHub، «افزودن سریع»: 413 تست، 412 موفق، 1 رد‌شده، `node --test` برابر 39. سطح‌های قفل منتظر تأیید مالک.
«حذف دائمی» محتوا برای ادمین (حذف سخت؛ migration اختیاری 021 فقط وقتی تریگرهای 007 فعال‌اند): 420 تست، 419 موفق، 1 رد‌شده.

## اولین کار در هر نشست جدید
فقط **audit خواندنی**: `git status`، `git log --oneline -15`، `git diff --name-status 6048ab2..HEAD`، سپس اگر PHP نصب است،
اجرای `php tests/run.php`. نتیجه را دقیق گزارش کن (passed / failed / skipped) و **متوقف شو** تا مالک checkpoint بعدی را تأیید کند.
پیشنهاد checkpoint بعدی: پس از B4.8 (هم‌ترازی هاست و `/learning`) نوبت B5.1 (export دیتاست) است.
