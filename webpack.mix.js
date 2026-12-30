// Blade serves versioned public assets directly. Stage release builds away from live files.
const mix = require('laravel-mix');
const output = 'storage/app/ui-build';
mix.setPublicPath(output).disableNotifications();
for (const file of ['zolo-tokens', 'zolo-components', 'zolo-display', 'app-shell', 'pages/optical-order-sheet', 'pages/index']) {
    mix.styles(['public/css/' + file + '.css'], output + '/css/' + file + '.css');
}
for (const file of ['zolo-display', 'optical-order-sheet', 'command-center-form']) {
    // Mix 5's legacy minifier cannot parse optional chaining. Validate and preserve the browser source.
    const source = 'public/js/' + file + '.js';
    new (require('vm').Script)(require('fs').readFileSync(source, 'utf8'), { filename: source });
    mix.copy(source, output + '/js/' + file + '.js');
}
mix.copyDirectory('public/fonts/inter', output + '/fonts/inter');
