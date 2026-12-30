{{-- Charte des PDF TYTO (modèle des devis Dash3, couleurs de la charte TYTO, filet doré en pied de page) : chaque type de document a sa couleur
     ($theme = PdfTheme::for(type)) pour les titres, filets, en-têtes de tableau, sections et total. --}}
@php $c = $theme ?? \App\Support\PdfTheme::for(null); @endphp
<style>
    @page { margin: 30mm 14mm 22mm 14mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111827; }
    header { position: fixed; top: -24mm; left: 0; right: 0; height: 21mm; border-bottom: 2px solid {{ $c['main'] }}; }
    header td { vertical-align: middle; }
    footer { position: fixed; bottom: -16mm; left: 0; right: 0; height: 14mm; font-size: 8px; color: #374151; text-align: center; border-top: 2px solid {{ \App\Support\PdfTheme::GOLD }}; padding-top: 2mm; }
    .logo { max-height: 18mm; max-width: 40mm; }
    .brand { font-size: 15px; font-weight: bold; color: #111827; padding-left: 3mm; letter-spacing: 0.5px; }
    .company { text-align: right; font-size: 9px; color: #374151; }
    h1 { font-size: 18px; margin: 0 0 2mm; color: {{ $c['main'] }}; }
    h2, h3 { color: {{ $c['main'] }}; }
    .muted { color: #4b5563; }
    .pre { white-space: pre-line; }
    .md p, .md ul, .md ol, .md blockquote { margin: 0 0 1.5mm; }
    .md ul, .md ol { padding-left: 5mm; }
    .md h1, .md h2, .md h3 { margin: 2mm 0 1mm; color: {{ $c['main'] }}; }
    .md h1 { font-size: 12px; } .md h2 { font-size: 11px; } .md h3 { font-size: 10px; }
    .md blockquote { border-left: 2px solid {{ $c['main'] }}; padding-left: 2mm; color: #374151; }
    .md code { background: {{ $c['pale'] }}; padding: 0 1px; }
    .md hr { border: none; border-top: 1px solid {{ $c['border'] }}; }
    .md a { color: {{ $c['main'] }}; }
    table { width: 100%; border-collapse: collapse; }
    .md table { margin: 0 0 2mm; }
    .md table th, .md table td { border: 1px solid {{ $c['border'] }}; padding: 1mm 1.5mm; vertical-align: top; font-size: inherit; }
    .md table th { background: {{ $c['pale'] }}; color: {{ $c['main'] }}; font-weight: bold; }
    .meta td { vertical-align: top; padding: 0; }
    .box { border: 1px solid {{ $c['border'] }}; border-radius: 4px; padding: 3mm; }

    /* Titre du document, en haut à droite (DEVIS / FACTURE …) */
    .doc-title { text-align: right; }
    .doc-title .type { font-size: 24px; font-weight: bold; color: {{ $c['main'] }}; text-transform: uppercase; line-height: 1; letter-spacing: 1px; }
    .doc-title .number { font-size: 12px; font-style: italic; color: #111827; margin-top: 1mm; }
    .doc-title .date { font-style: italic; color: #4b5563; }
    .label { font-weight: bold; font-size: 11px; }
    .doc-parties td { vertical-align: top; padding: 0; font-size: 11px; }

    /* Tableau des lignes */
    .lines { margin-top: 5mm; border: 1px solid {{ $c['main'] }}; }
    .lines th { background: {{ $c['main'] }}; color: #fff; text-align: left; padding: 2.2mm 2mm; font-size: 10.5px; font-weight: bold; border-right: 1px solid #ffffff; }
    .lines th:last-child { border-right: none; }
    .lines td { padding: 2mm; border: 1px solid #cbd5e1; vertical-align: middle; }
    .lines .section td { background: {{ $c['light'] }}; font-weight: bold; color: {{ $c['dark'] }}; text-align: center; text-transform: uppercase; border: 1px solid {{ $c['border'] }}; }
    .lines .subtotal td { font-weight: bold; background: #e5e7eb; text-align: left; }
    .lines .subtotal td.num { text-align: right; }
    .designation { font-weight: bold; }
    .num { text-align: right; white-space: nowrap; }
    .lines td.num, .lines td.center { text-align: center; }
    .lines td.num.right { text-align: right; }
    .center { text-align: center; }
    .ref { font-size: 8px; color: #6b7280; font-weight: normal; }
    .zero td { color: #9ca3af; }

    /* Bloc du bas, sans cadre : signature et cachet à gauche, totaux à droite */
    .bottom { margin-top: 5mm; }
    .bottom > tbody > tr > td, .bottom > tr > td { vertical-align: middle; padding: 2mm 0; }
    .bottom .sign-cell { text-align: center; }
    .totals td { padding: 2mm 2.5mm; font-size: 11.5px; font-weight: bold; background: {{ $c['pale'] }}; border-bottom: 1px solid #fff; }
    .totals .grand td { font-size: 12.5px; background: {{ $c['main'] }}; color: #fff; }
    .totals .light td { font-weight: normal; background: #fff; }

    .signs { width: auto; margin: 0 auto; }
    .signs td { padding: 0 2mm; vertical-align: middle; text-align: center; }
    .signs img { max-height: 28mm; max-width: 42mm; }
    .avoid-break { page-break-inside: avoid; }
    .badge-paid { color: #059669; font-weight: bold; }
</style>
