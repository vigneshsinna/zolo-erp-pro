<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Lens order form</title>
<link rel="stylesheet" href="{{ asset('vendor/bootstrap/css/bootstrap.min.css') }}"></head>
<body class="container py-4">
<h1>Lens order form</h1>
<p>Shop __________________________ Phone __________________ Date ______________</p>
<p>Party order no. ___________________________ Contact _________________________</p>
<p>Write the sign for each power. Use PL for plano. Leave an unused eye blank.</p>
@foreach(range(1,4) as $n)
<hr><p>{{ $n }}. Brand ________________ Product ______________________ Pair / R / L ______</p>
<table class="table table-bordered"><thead><tr><th>Eye</th><th>SPH</th><th>CYL</th><th>AXIS °</th><th>ADD</th><th>Diameter</th></tr></thead>
<tbody>@foreach(['Right','Left'] as $eye)<tr><th>{{ $eye }}</th>@for($i=0;$i<5;$i++)<td>________</td>@endfor</tr>@endforeach</tbody></table>
<p>Coating / notes ___________________________________________________________</p>
@endforeach
</body></html>
