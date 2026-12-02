@props(['title' => 'Masuk — AI SOAP Generator'])

<!DOCTYPE html>
<html lang="id" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-[#F8FAFC] text-[#1E293B]">
    <div class="min-h-screen flex flex-col justify-center items-center px-4 py-10">
        {{ $slot }}
    </div>
</body>
</html>
