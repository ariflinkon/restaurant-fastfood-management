# লাইভ সার্ভার

অ্যাপ থাকে `~/domains/geckox.net/resto-app` ফোল্ডারে, আর `public_html/resto` তার `public` ফোল্ডারের লিংক।

## প্রথমবার

1. hPanel-এ একটি ডাটাবেস ও একই নামের ইউজার বানান।
2. geckox.net-এর `.env`-তে ৬৪ অক্ষরের `RESTO_TOOL_SECRET` দিন, তারপর সেখানে `php artisan optimize` চালান।
3. রিপোটি `resto-app` নামে ক্লোন করে ভেতরে গিয়ে চালান:

```sh
RESTO_DB=নাম RESTO_DB_PASS=অস্থায়ী-পাসওয়ার্ড /opt/alt/php83/usr/bin/php deploy/configure.php ../geckox/.env
sh deploy/install.sh
```

4. `~/domains/geckox.net/geckox-cron/apps.conf`-এ এই লাইন যোগ করুন, তারপর `bash run.sh check` চালান। নতুন কোনো cron job লাগে না।

```
resto | /opt/alt/php83/usr/bin/php | /home/u612047205/domains/geckox.net/resto-app | |
```

5. দুই মিনিট পরে `php artisan resto:check` চালান। সব লাইনে OK থাকতে হবে।

## আপডেট

```sh
php artisan resto:backup && git pull --ff-only && sh deploy/install.sh && php artisan resto:check
```

## ব্যাকআপ

প্রতি রাতে ৩:১০-এ পুরো ডাটাবেসের তালাবদ্ধ কপি তৈরি হয়, ১৪ দিন থাকে। ফেরত আনতে `php artisan resto:restore <ফাইল>`। এই কপি খুলতে `.env`-এর `APP_KEY` লাগে। `APP_KEY` হারালে ছবি ও ব্যাকআপ আর কখনো খোলা যাবে না, তাই এর একটি কপি নিরাপদ জায়গায় রাখুন।
