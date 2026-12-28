<!DOCTYPE html>
<html lang="{{ $language }}" dir="{{ $language === 'ar' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title>{{ $say('title') }}</title>
<style>
:root { --page: {{ $c['light']['page'] }}; --paper: {{ $c['light']['paper'] }}; --text: {{ $c['light']['text'] }}; --quiet: {{ $c['light']['quiet'] }}; --line: {{ $c['light']['line'] }}; --main: {{ $c['light']['main'] }}; --on: {{ $c['light']['on'] }}; --mark: {{ $c['light']['mark'] }}; }
@media (prefers-color-scheme: dark) { :root { --page: {{ $c['dark']['page'] }}; --paper: {{ $c['dark']['paper'] }}; --text: {{ $c['dark']['text'] }}; --quiet: {{ $c['dark']['quiet'] }}; --line: {{ $c['dark']['line'] }}; --main: {{ $c['dark']['main'] }}; --on: {{ $c['dark']['on'] }}; --mark: {{ $c['dark']['mark'] }}; } }
* { box-sizing: border-box; }
body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 1rem; background: var(--page); color: var(--text); font: 1rem/1.6 -apple-system, 'Segoe UI', Roboto, 'Noto Sans', 'Noto Sans Arabic', sans-serif; }
main { width: min(30rem, 100%); padding: 2rem; border: 1px solid var(--line); border-radius: 12px; background: var(--paper); overflow-wrap: anywhere; }
h1 { margin: 0 0 .5rem; font-size: 1.375rem; line-height: 1.3; }
p { margin: 0 0 1rem; }
.quiet { color: var(--quiet); font-size: .9375rem; }
button { min-height: 2.75rem; padding: .5rem 1.25rem; border: 0; border-radius: 8px; background: var(--main); color: var(--on); font: inherit; font-weight: 600; cursor: pointer; transition: transform 140ms ease-out; }
button:active { transform: scale(.97); }
button:focus-visible, a:focus-visible { outline: 2px solid var(--mark); outline-offset: 2px; }
a { color: var(--mark); }
@media (prefers-reduced-motion: reduce) { button { transition: none; } }
</style>
</head>
<body>
<main>
<p class="quiet"><bdi>{{ $name }}</bdi></p>
<h1 role="status">{{ $say($state === 'wrong' ? 'wrong' : ($state === 'off' ? 'is_off' : ($fresh ? 'ask' : 'is_on'))) }}</h1>
<p>{{ $say($state === 'wrong' ? 'wrong_text' : ($state === 'off' ? 'off_text' : ($fresh ? 'ask_text' : 'on_text'))) }}</p>
@if ($state !== 'wrong')
<form method="post">
<input type="hidden" name="to" value="{{ $state === 'off' ? 'on' : 'off' }}">
<button>{{ $say($state === 'off' ? 'switch_on' : 'switch_off') }}</button>
</form>
@endif
<p class="quiet" style="margin: 1.25rem 0 0"><a href="{{ $home }}">{{ $say('home') }}</a></p>
</main>
</body>
</html>
