<!doctype html>
<html lang="bn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $brand['name'] }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-content: center; gap: 20px; padding: 24px; background: #F5F5F5; color: #241614; font: 500 18px/1.6 sans-serif; text-align: center; }
        a { display: block; padding: 14px 28px; background: {{ $brand['colours']['main'] }}; color: #fff; text-decoration: none; font-weight: 700; border-radius: 6px; }
    </style>
</head>
<body>
    <div>অ্যাপে ফিরে যাচ্ছেন। নিজে না খুললে বাটনে চাপুন।</div>
    <a href="{{ $to }}">অ্যাপ খুলুন</a>
    <script>location.href = {{ Js::from($to) }};</script>
</body>
</html>
