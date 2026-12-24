<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="icon" href="{{ systemLogo() }}">
    <title inertia>{{ systemAppName() }}</title>
    {{ systemBrandStyle() }}
    {{-- Indicateur affiché tant que React n'a rien rendu dans #app ; styles en ligne pour ne dépendre d'aucun fichier. --}}
    <style>
        #chargement-page{display:none}
        #app:empty + #chargement-page{position:fixed;inset:0;display:flex;align-items:center;justify-content:center}
        #chargement-page svg{width:48px;height:48px;fill:var(--color-primary,#006400);animation:chargement-page .9s steps(8) infinite}
        @keyframes chargement-page{to{transform:rotate(360deg)}}
    </style>
    @viteReactRefresh
    @vite('resources/js/admin.tsx')
    @inertiaHead
</head>
<body class="font-sans antialiased">
    @inertia
    <div id="chargement-page" role="status" aria-label="Chargement de la page">
        <svg viewBox="0 0 48 48" aria-hidden="true">
            <circle cx="24" cy="6" r="4"/>
            <circle cx="11.3" cy="11.3" r="4" opacity=".85"/>
            <circle cx="6" cy="24" r="4" opacity=".7"/>
            <circle cx="11.3" cy="36.7" r="4" opacity=".55"/>
            <circle cx="24" cy="42" r="4" opacity=".42"/>
            <circle cx="36.7" cy="36.7" r="4" opacity=".3"/>
            <circle cx="42" cy="24" r="4" opacity=".2"/>
            <circle cx="36.7" cy="11.3" r="4" opacity=".12"/>
        </svg>
    </div>
</body>
</html>
