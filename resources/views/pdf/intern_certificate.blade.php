@php $theme = \App\Support\PdfTheme::for('internship'); $date = fn ($d) => $d?->format('d/m/Y'); @endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Attestation de stage — {{ $intern->fullName() }}</title>
@include('pdf.partials.styles', ['theme' => $theme])
<style>
    .title { text-align: center; margin: 22mm 0 14mm; }
    .title h1 { font-size: 22px; letter-spacing: 1px; text-transform: uppercase; }
    .body { font-size: 11.5pt; line-height: 1.8; text-align: justify; margin: 0 8mm; }
    .sign { margin: 18mm 8mm 0 0; text-align: right; font-size: 11pt; }
</style>
</head>
<body>
@include('pdf.partials.header_footer', ['bank' => null])

<div class="title"><h1>Attestation de stage</h1></div>

<div class="body">
    <p>
        @php
            $identity = collect([$company->legal_form, $company->address ? 'sise '.trim($company->address.($company->city ? ', '.$company->city : '')) : null])->filter()->implode(', ');
        @endphp
        La société <strong>{{ $company->name }}</strong>{{ $identity ? ', '.$identity : '' }},
        atteste que <strong>{{ $intern->firstname }} {{ mb_strtoupper($intern->lastname) }}</strong>
        a effectué un stage au sein de l'entreprise du <strong>{{ $date($intern->start_date) }}</strong>
        au <strong>{{ $date($intern->end_date) }}</strong>, soit une durée de <strong>{{ $intern->duration() }}</strong>.
    </p>
    <p>En foi de quoi, la présente attestation lui est délivrée pour servir et valoir ce que de droit.</p>
</div>

<div class="sign">
    <div>Fait{{ $company->city ? ' à '.$company->city : '' }}, le {{ now()->format('d/m/Y') }}</div>
    <div class="muted" style="margin-top:2mm">Pour {{ $company->name }}</div>
    @include('pdf.partials.signature')
</div>
</body>
</html>
