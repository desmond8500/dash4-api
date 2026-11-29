@php $theme = \App\Support\PdfTheme::for('proposal'); @endphp
<!DOCTYPE html>
<html lang="fr">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
<title>Proposition technique {{ $quote->number }}</title>
@include('pdf.partials.styles', ['theme' => $theme])
</head>
<body>
@if ($options['show_footer'])
    @include('pdf.partials.header_footer', ['bank' => null, 'showLogo' => $options['show_logo']])
@endif

@include('pdf.partials.proposal_body')
</body>
</html>
