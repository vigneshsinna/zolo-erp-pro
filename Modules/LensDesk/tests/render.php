<?php
// Render real Blade bodies in an isolated shell for the Playwright contract test.
if (PHP_SAPI !== 'cli' || getenv('ERP_TEST_MYSQL') !== '1' || !str_starts_with(getenv('DB_DATABASE') ?: '', 'zolo_test_')) {
    exit(1);
}
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$url = 'http://lens.test';
app('url')->forceRootUrl($url);
$dir = sys_get_temp_dir().'/'.uniqid('ld-',true);
mkdir($dir.'/backend/layout', 0700, true);
file_put_contents($dir.'/backend/layout/main.blade.php', '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="fixture"><link rel="stylesheet" href="/bootstrap.css"></head><body>@yield("content") @stack("scripts")</body></html>');
app('view')->getFinder()->prependLocation($dir);
$customers = collect([(object) ['id'=>11,'name'=>'Lens shop','city'=>'City','phone_number'=>'123'],
    (object) ['id'=>12,'name'=>'Second shop','city'=>'City','phone_number'=>'456']]);
$warehouses = collect([(object) ['id'=>1,'name'=>'Main']]);
$brands = collect([(object) ['id'=>1,'title'=>'Sample']]);
$permissions = ['products-edit','purchases-index','warehouse-stock-report'];
$prices = $pending = $skus = new Illuminate\Pagination\LengthAwarePaginator([],0,20);
$fixtures = [
    'create' => compact('customers','warehouses','brands','permissions') + [
        'businessDate'=>'2026-12-21','idempotencySeed'=>(string) Illuminate\Support\Str::uuid(),
        'suppliers'=>[2=>'Lab'],'canCreate'=>true,'labReceiptEnabled'=>true,
    ],
    'switch'=>['simple'=>true],
    'stock'=>compact('prices','pending','skus') + [
        'errors'=>new Illuminate\Support\ViewErrorBag(), 'manage'=>true,'report'=>true,'purchase'=>true,
        'receive'=>true,'warehouses'=>[1=>'Main'],'warehouse'=>1,'suppliers'=>[2=>'Lab'],'from'=>'2026-01-01',
    ],
    'review'=>['kind'=>'prices','data'=>['rows'=>[2=>['11','Lens','420','2026-01-01','2026-12-31']]],
        'plan'=>[['label'=>'Lens']],'id'=>'test'],
    'paper'=>[],
    'settings'=>['enabled'=>true,'scope'=>'test'],
];
foreach ($fixtures as $name=>$data) {
    file_put_contents($dir.'/'.$name.'.html',view('lensdesk::'.$name,$data)->render());
}
echo $dir;
