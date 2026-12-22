<!DOCTYPE html>
{{--
    What somebody gets who asked for pages too often (bootstrap/app.php). Whoever hammers the site gets it for every
    request, so it must cost next to nothing: no script, no style sheet, no typeface, nothing from the database. Its
    one picture is the logo that every page of the site carries: the web server hands that file out without starting
    PHP, and a program that hammers the site does not ask for pictures. The Content-Security-Policy forbids <style>
    elements, so the look of app.css is repeated here in style="" attributes.
--}}
<html lang="{{ app()->getLocale() }}" style="background:#030b18">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <meta name="theme-color" content="#030b18">
    <meta name="robots" content="noindex">
    <title>{{ __('site.error.429_title') }} | SC Killboard</title>
</head>
<body style="display:flex;min-height:100vh;min-height:100dvh;flex-direction:column;margin:0;background:radial-gradient(ellipse at 78% 28%,rgb(36 104 178/.36),rgb(18 60 112/.15) 45%,transparent 72%);color:#ebf6ff;font:400 1.0625rem/1.5 system-ui,-apple-system,sans-serif">
    <header style="border-bottom:1px solid rgb(104 168 226/.3);background:rgb(4 14 30/.8)">
        <div style="box-sizing:border-box;max-width:90rem;margin:0 auto;padding:.5rem clamp(1rem,3.65vw,1.75rem)">
            <a href="/" style="display:inline-block;padding:.5625rem 0;color:#ebf6ff;font-size:1.625rem;font-weight:700;line-height:1;text-decoration:none;outline-color:#85d0ff;outline-offset:3px">SC Killboard</a>
        </div>
    </header>
    <main style="box-sizing:border-box;width:100%;max-width:90rem;flex:1;margin:0 auto;padding:0 clamp(1rem,3.65vw,1.75rem)">
        <div style="box-sizing:border-box;max-width:38rem;margin-top:clamp(2.5rem,8vw,4rem);padding:1.125rem clamp(1rem,3.2vw,1.25rem) 1.5rem;border:1px solid rgb(104 168 226/.3);background:linear-gradient(-45deg,transparent 1.0607rem,#6fbcf5 0 calc(1.0607rem + 1.5px),transparent 0) right bottom/2.25rem 2.25rem no-repeat border-box,linear-gradient(rgb(12 35 65/.87),rgb(5 17 36/.89)) border-box;clip-path:polygon(0 0,100% 0,100% calc(100% - 1.5rem),calc(100% - 1.5rem) 100%,0 100%)">
            <h1 style="margin:0;font-size:clamp(1.875rem,3.4vw,2.5rem);font-weight:700;line-height:1.08;overflow-wrap:anywhere">{{ __('site.error.429_title') }}</h1>
            <p style="margin:1rem 0 0;font-size:1.125rem;line-height:1.75rem">{{ __('site.error.429_text') }}</p>
            {{-- The corner is cut with a gradient here, not with a clip-path: that would cut the browser's focus ring off too. --}}
            <p style="margin:1.5rem 0 0"><a href="{{ request()->fullUrl() }}" style="display:inline-flex;box-sizing:border-box;min-height:2.875rem;align-items:center;padding:.375rem 1.5rem;background:linear-gradient(-45deg,transparent .53rem,#49b1ff 0);color:#02101f;font-weight:700;line-height:1.2;text-align:center;text-decoration:none;outline-color:#85d0ff;outline-offset:3px">{{ __('site.error.again') }}</a></p>
        </div>
    </main>
    {{--
        The logo and the words the Star Citizen Fankit Agreement prescribes, on every page and unchanged, as in
        FanNotice.vue. Where the words do not fit beside the logo, on a phone, they go below it.
    --}}
    <footer style="margin-top:5rem;border-top:1px solid rgb(104 168 226/.3);background:rgb(4 14 30/.88)">
        <div style="box-sizing:border-box;max-width:90rem;margin:0 auto;padding:2.25rem clamp(1rem,3.65vw,1.75rem)">
            <div style="display:flex;max-width:56rem;flex-wrap:wrap;align-items:flex-start;gap:1rem 1.75rem">
                <img src="/images/made-by-the-community.webp" alt="Star Citizen, made by the community" width="112" height="112" style="flex:none;width:clamp(6rem,25vw,7rem);height:auto">
                <div style="flex:1 1 18rem;min-width:0">
                    <p style="margin:0;font-size:1.125rem;font-weight:600;line-height:1.375">{{ str_replace('{author}', config('killboard.author.name'), __('site.footer.fansite')) }}</p>
                    <p lang="en" style="margin:.625rem 0 0;font-size:1rem">This site is not endorsed by or affiliated with the Cloud Imperium or Roberts Space Industries group of companies. All game content and materials are copyright Cloud Imperium Rights LLC and Cloud Imperium Rights Ltd. Star Citizen®, Squadron 42®, Roberts Space Industries®, and Cloud Imperium® are registered trademarks of Cloud Imperium Rights LLC. All rights reserved.</p>
                </div>
            </div>
        </div>
    </footer>
</body>
</html>
