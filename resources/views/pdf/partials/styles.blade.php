{{-- Charte des PDF (modèle des devis Dash3, couleurs plus vives) : bleu franc pour les titres et
     les en-têtes de tableau, sections en bleu clair, sous-totaux en gris, total en bleu. --}}
<style>
    @page { margin: 30mm 14mm 22mm 14mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111827; }
    header { position: fixed; top: -24mm; left: 0; right: 0; height: 21mm; border-bottom: 2px solid #0a64e6; }
    header td { vertical-align: middle; }
    footer { position: fixed; bottom: -16mm; left: 0; right: 0; height: 14mm; font-size: 8px; color: #374151; text-align: center; border-top: 2px solid #0a64e6; padding-top: 2mm; }
    footer .page:after { content: counter(page) " / " counter(pages); }
    footer .page { color: #6b7280; }
    .logo { max-height: 18mm; max-width: 40mm; }
    .brand { font-size: 15px; font-weight: bold; color: #111827; padding-left: 3mm; }
    .company { text-align: right; font-size: 9px; color: #374151; }
    h1 { font-size: 18px; margin: 0 0 2mm; color: #0a64e6; }
    h2, h3 { color: #0a64e6; }
    .muted { color: #4b5563; }
    .pre { white-space: pre-line; }
    .md p, .md ul, .md ol, .md blockquote { margin: 0 0 1.5mm; }
    .md ul, .md ol { padding-left: 5mm; }
    .md h1, .md h2, .md h3 { margin: 2mm 0 1mm; color: #0a64e6; }
    .md h1 { font-size: 12px; } .md h2 { font-size: 11px; } .md h3 { font-size: 10px; }
    .md blockquote { border-left: 2px solid #0a64e6; padding-left: 2mm; color: #374151; }
    .md code { background: #eef4ff; padding: 0 1px; }
    .md hr { border: none; border-top: 1px solid #c7dcff; }
    .md a { color: #0a64e6; }
    table { width: 100%; border-collapse: collapse; }
    .meta td { vertical-align: top; padding: 0; }
    .box { border: 1px solid #9ec5ff; border-radius: 4px; padding: 3mm; }

    /* Titre du document, en haut à droite (DEVIS / FACTURE …) */
    .doc-title { text-align: right; }
    .doc-title .type { font-size: 24px; font-weight: bold; color: #0a64e6; text-transform: uppercase; line-height: 1; }
    .doc-title .number { font-size: 12px; font-style: italic; color: #111827; margin-top: 1mm; }
    .doc-title .date { font-style: italic; color: #4b5563; }
    .label { font-weight: bold; font-size: 11px; }
    .doc-parties td { vertical-align: top; padding: 0; font-size: 11px; }

    /* Tableau des lignes */
    .lines { margin-top: 5mm; border: 1px solid #0a64e6; }
    .lines th { background: #0a64e6; color: #fff; text-align: left; padding: 2.2mm 2mm; font-size: 10.5px; font-weight: bold; border-right: 1px solid #ffffff; }
    .lines th:last-child { border-right: none; }
    .lines td { padding: 2mm; border: 1px solid #cbd5e1; vertical-align: middle; }
    .lines .section td { background: #d3e5ff; font-weight: bold; color: #062f6e; text-align: center; text-transform: uppercase; border: 1px solid #9ec5ff; }
    .lines .subtotal td { font-weight: bold; background: #e5e7eb; text-align: left; }
    .lines .subtotal td.num { text-align: right; }
    .designation { font-weight: bold; }
    .num { text-align: right; white-space: nowrap; }
    .lines td.num, .lines td.center { text-align: center; }
    .lines td.num.right { text-align: right; }
    .center { text-align: center; }
    .ref { font-size: 8px; color: #6b7280; font-weight: normal; }
    .zero td { color: #9ca3af; }

    /* Bloc du bas : signature et cachet à gauche, totaux encadrés à droite */
    .bottom { margin-top: 5mm; border: 1px solid #111827; }
    .bottom > tbody > tr > td, .bottom > tr > td { vertical-align: middle; padding: 2mm; }
    .bottom .sign-cell { border-right: 1px solid #111827; text-align: center; }
    .totals td { padding: 2mm 2.5mm; font-size: 11.5px; font-weight: bold; border: 1px solid #6b7280; background: #e8edf5; }
    .totals .grand td { font-size: 12.5px; background: #0a64e6; color: #fff; border-color: #0a64e6; }
    .totals .light td { font-weight: normal; background: #fff; }

    .signs { width: auto; margin: 0 auto; }
    .signs td { padding: 0 2mm; vertical-align: middle; text-align: center; }
    .signs img { max-height: 28mm; max-width: 42mm; }
    .avoid-break { page-break-inside: avoid; }
    .badge-paid { color: #059669; font-weight: bold; }
</style>
