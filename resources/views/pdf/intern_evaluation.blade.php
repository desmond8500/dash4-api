@php
    $e = $evaluation;
    $dept = $intern->department ?: 'Génie électrique';
    $isGe = mb_strtolower(trim($dept)) === 'génie électrique';
    $evalDate = $e['date'] ? \Illuminate\Support\Carbon::parse($e['date']) : today();
    $grade = $e['grade'] === null ? '' : rtrim(rtrim(number_format($e['grade'], 2, ',', ''), '0'), ',');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Fiche d'évaluation de stage — {{ $intern->fullName() }}</title>
<style>
    @page { margin: 14mm 16mm 20mm 16mm; }
    body { font-family: DejaVu Serif, serif; font-size: 10.5pt; color: #000; }
    footer { position: fixed; bottom: -12mm; left: 0; right: 0; height: 8mm; border-top: 1px solid #000; padding-top: 1.5mm; font-size: 8.5pt; }
    footer td { padding: 0; }
    table { width: 100%; border-collapse: collapse; }
    .head { border: 1px solid #000; }
    .head td { vertical-align: middle; }
    .head .logo { width: 30mm; border-right: 1px solid #000; text-align: center; padding: 2mm; }
    .head .logo img { width: 24mm; }
    .head .names { text-align: center; font-weight: bold; font-size: 12pt; line-height: 1.55; padding: 2mm 0 0; }
    .head .stage { border-top: 1px solid #000; text-align: center; font-weight: bold; font-size: 9.5pt; padding: 1mm 0; margin: 1.5mm 6mm 0; }
    .ident { margin-top: 12mm; }
    .ident td { padding: 1mm 0; vertical-align: top; }
    .ident .k { width: 42mm; font-weight: bold; }
    .note { font-size: 8.5pt; margin: 8mm 0 1mm; }
    h2 { text-align: center; font-size: 14pt; margin: 4mm 0 2mm; }
    .row { margin: 2.5mm 0; }
    .row .k { text-decoration: underline; }
    .val { font-family: DejaVu Sans, sans-serif; font-size: 9pt; }
    .box { display: inline-block; width: 3.2mm; height: 3.2mm; border: 1px solid #000; text-align: center; line-height: 3.2mm; font-family: DejaVu Sans, sans-serif; font-size: 7.5pt; font-weight: bold; vertical-align: middle; }
    .sign { text-align: center; margin-top: 4mm; }
    .sign .t { font-weight: bold; }
    .signs td { text-align: center; }
    .signs img { max-height: 24mm; max-width: 55mm; }
    .page2 { page-break-before: always; }
    .grid-title { font-weight: bold; margin: 4mm 0 1mm; }
    .section { text-align: center; font-weight: bold; margin: 3.5mm 0 1mm; }
    .grid { font-size: 8pt; }
    .grid td { border: 1px solid #000; padding: 1mm 1mm; vertical-align: middle; }
    .grid .n { width: 4mm; text-align: center; }
    .grid .c { width: 33mm; }
    .grid .o .box { margin-right: 1mm; }
</style>
</head>
<body>
<footer><table><tr>
    <td>BP. : 15 475 Dakar Fann</td>
    @if ($isGe)<td style="text-align:center">Tél. : 33 8 25 47 23</td><td style="text-align:right">email : genie.electrique@esp.sn</td>@endif
</tr></table></footer>

@php
    $header = function (?string $subtitle) use ($schoolLogo, $dept) {
        return view('pdf.partials.esp_header', ['schoolLogo' => $schoolLogo, 'dept' => $dept, 'subtitle' => $subtitle])->render();
    };
@endphp

{!! $header('STAGE '.$intern->year) !!}

<table class="ident">
    <tr><td class="k">Stagiaire</td><td>: <span class="val">{{ $intern->fullName() }}</span></td></tr>
    <tr><td class="k">Stage effectué à</td><td>: <span class="val">{{ $company->name }}</span></td></tr>
    <tr><td class="k">Tuteur d'entreprise</td><td>: <span class="val">{{ $intern->company_tutor }}</span></td></tr>
    <tr><td class="k">Professeur suiveur</td><td>: <span class="val">{{ $intern->academic_supervisor }}</span></td></tr>
</table>

<div class="note">La partie suivante est à remplir par l'entreprise</div>

<h2>QUESTIONS GÉNÉRALES :</h2>
<div class="row"><span class="k">Thème du stage</span> : <span class="val">{{ $intern->topic }}</span></div>
<div class="row">
    <span class="k">Rapport entreprise</span> : l'entreprise possède-t-elle son rapport ?
    &nbsp;&nbsp;&nbsp; Oui <span class="box">{{ $e['has_report'] === true ? 'X' : '' }}</span>
    &nbsp;&nbsp;&nbsp; Non <span class="box">{{ $e['has_report'] === false ? 'X' : '' }}</span>
</div>

<h2>GRILLE D'ÉVALUATION :</h2>
<div class="row">Veuillez mettre une croix dans la ou les rubriques concernées (grille jointe ou au verso)</div>

<h2>APPRÉCIATIONS DU STAGIAIRE :</h2>
<div class="row"><span class="k">générale</span> : <span class="val">{{ $e['general'] }}</span></div>
<div class="row"><span class="k">points forts</span> : <span class="val">{{ $e['strengths'] }}</span></div>
<div class="row"><span class="k">points faibles</span> : <span class="val">{{ $e['weaknesses'] }}</span></div>

<h2>OBSERVATIONS SUR LE STAGE :</h2>
<div class="row"><span class="k">Problème rencontré pendant le stage</span> : <span class="val">{{ $e['problems'] }}</span></div>
<div class="row"><span class="k">Note stage sur 20</span> : <span class="val">{{ $grade }}</span></div>

<div class="sign">
    <div class="t">Date, cachet de l'entreprise et signature</div>
    <div class="val" style="margin-top:2mm">{{ $company->city ?: 'Dakar' }}, le {{ $evalDate->locale('fr')->isoFormat('D MMMM YYYY') }}</div>
    @if ($signature || $stamp)
    <table class="signs"><tr>
        @if ($signature)<td><img src="{{ $signature }}" alt=""></td>@endif
        @if ($stamp)<td><img src="{{ $stamp }}" alt=""></td>@endif
    </tr></table>
    @endif
</div>

<div class="page2">
    {!! $header("GRILLE D'ÉVALUATION DU STAGE DE L'ÉTUDIANT :") !!}
    <div class="grid-title">Évaluation du stagiaire par l'entreprise</div>
    @foreach ($grid as $section)
        <div class="section">{{ $section['label'] }}</div>
        <table class="grid">
            @foreach ($section['criteria'] as $i => $c)
                @php $chosen = ((array) $e['grid'])[$section['key'].'-'.$c['key']] ?? null; @endphp
                <tr>
                    <td class="n">{{ $i + 1 }}</td>
                    <td class="c">{{ $c['label'] }}</td>
                    @foreach ($c['options'] as $j => $option)
                        <td class="o"><span class="box">{{ $chosen === $j ? 'X' : '' }}</span> {{ $option }}</td>
                    @endforeach
                </tr>
            @endforeach
        </table>
    @endforeach
</div>
</body>
</html>
