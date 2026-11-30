{{-- A placeholder block with a moving glare; size it with classes, e.g. <x-feedback.skeleton class="h-24" />. --}}
@once
    <style>
        .fb-skel { position: relative; overflow: hidden; background: rgb(0 0 0 / .07); }
        .dark .fb-skel { background: rgb(255 255 255 / .08); }
        .fb-skel::after { content: ''; position: absolute; inset: 0; transform: translateX(-100%); background: linear-gradient(90deg, transparent, rgb(255 255 255 / .55), transparent); animation: fb-skel-glare 1.4s ease-in-out infinite; }
        .dark .fb-skel::after { background: linear-gradient(90deg, transparent, rgb(255 255 255 / .12), transparent); }
        @keyframes fb-skel-glare { to { transform: translateX(100%); } }
        @media (prefers-reduced-motion: reduce) { .fb-skel::after { animation: none; } }
    </style>
@endonce
<div {{ $attributes->class(['fb-skel rounded-lg']) }} aria-hidden="true"></div>
