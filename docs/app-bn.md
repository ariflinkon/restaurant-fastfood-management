# Android অ্যাপ

`ui/`-তে বদল পুশ হলে GitHub Actions-এর **phone app** কাজটি নিজেই অ্যাপ বানায়। নাম, রং ও আইকন অ্যাডমিন প্যানেল থেকে আসে।

- রিপোর Secrets-এ চাবি না থাকলে শুধু পরীক্ষার APK হয়, সেটি Releases-এ `test-` নামে ওঠে। স্বাক্ষর করা অ্যাপ বসানোর আগে সেটি ফোন থেকে মুছতে হবে।
- চাবি থাকলে স্বাক্ষর করা APK ও AAB হয়। Actions পেজে **Run workflow** চেপে `release` টিক দিলে তা Releases-এ ওঠে।

দোকানদার অ্যাপ নামান `https://geckox.net/downloads/geckox-resto/android` থেকে। নতুন APK তুলতে অ্যাডমিন প্যানেলে Products, Restaurant & Fast Food, **App releases**-এ যান। প্রতিবার build নম্বর আগেরটার চেয়ে বড় হতে হবে।

দরকারি Secrets: `ANDROID_KEYSTORE` (keystore ফাইলের base64), `ANDROID_KEYSTORE_PASSWORD`, `ANDROID_KEY_ALIAS`, `ANDROID_KEY_PASSWORD`।

keystore ফাইল ও পাসওয়ার্ড কখনো রিপোতে রাখবেন না। চাবি হারালে পুরনো অ্যাপের ওপর নতুন আপডেট আর বসবে না, তাই দুই জায়গায় কপি রাখুন।

নেট না থাকলেও অ্যাপ দোকানের Wi-Fi দিয়ে সরাসরি নেটওয়ার্ক প্রিন্টারে KOT পাঠায়। অ্যাপ SMS পড়ার বা পাঠানোর অনুমতি চায় না।
