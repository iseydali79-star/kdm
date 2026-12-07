<?php
// =====================================================================
// تنظیمات اتصال به دیتابیس MySQL و امنیت سامانه — قبل از اجرا روی هاست تنظیم کنید
// =====================================================================

define('DB_HOST', 'localhost');
define('DB_NAME', 'YOUR_DATABASE_NAME');
define('DB_USER', 'YOUR_DATABASE_USER');
define('DB_PASS', 'YOUR_DATABASE_PASS');
define('DB_CHARSET', 'utf8mb4');

// کلید امنیتی نصب بسته بروزرسانی ZIP (فقط حساب سازنده؛ بهتر است برای هر مشتری یک کلید متفاوت بگذارید)
define('UPDATE_SECRET_KEY', '0e6ce66bd9f65283fca99367');

// تنظیمات پشتیبانی و حساب سازنده سامانه (بررسی ۱۰۰٪ سمت سرور با هش امن)
define('SUPPORT_PHONE', '09383717694');
define('CREATOR_USERNAME', 'mohsen');
define('CREATOR_FULL_NAME', 'محسن حتم‌لو');
define('CREATOR_PASSWORD_HASH', '$2y$10$vztIDpNbXP/9EgcuwAiR6eHHmdpoDK9uNDjbiCfmpJafzFWOTfFhi');

// منطقه زمانی ایران
date_default_timezone_set('Asia/Tehran');

// نام نشست امن و نسخه پایه
define('SESSION_NAME', 'FEED_BATCH_SESS');
define('APP_VERSION', '1.1.0');
