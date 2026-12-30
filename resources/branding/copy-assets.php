<?php

$root = dirname(__DIR__, 3);
$source = __DIR__;

$portalsWithPreloader = ['feeder-admin', 'feeder-supplier', 'feeder-reseller'];
$allPortals = ['feeder-admin', 'feeder-supplier', 'feeder-reseller', 'feeder-storefront', 'feeder-files'];

foreach ($allPortals as $portal) {
    $public = $root.DIRECTORY_SEPARATOR.$portal.DIRECTORY_SEPARATOR.'public';
    $images = $public.DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.'images';

    if (! is_dir($public)) {
        fwrite(STDERR, "Missing public directory for {$portal}\n");
        exit(1);
    }

    if (! is_dir($images) && in_array($portal, ['feeder-admin', 'feeder-supplier', 'feeder-reseller', 'feeder-storefront'], true)) {
        mkdir($images, 0777, true);
    }

    copy($source.'/favicon.ico', $public.'/favicon.ico');

    if (is_dir($images)) {
        copy($source.'/favicon.png', $images.'/favicon.png');
        copy($source.'/favicon-32x32.png', $images.'/favicon-32x32.png');
        copy($source.'/apple-touch-icon.png', $images.'/apple-touch-icon.png');
    } else {
        copy($source.'/favicon.png', $public.'/favicon.png');
        copy($source.'/apple-touch-icon.png', $public.'/apple-touch-icon.png');
    }
}

foreach ($portalsWithPreloader as $portal) {
    $public = $root.DIRECTORY_SEPARATOR.$portal.DIRECTORY_SEPARATOR.'public';
    $css = $public.DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.'css';
    $js = $public.DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.'js';
    $data = $public.DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.'data';

    if (! is_dir($data)) {
        mkdir($data, 0777, true);
    }

    copy($source.'/feeder-branding.css', $css.'/feeder-branding.css');
    copy($source.'/feeder-preloader.js', $js.'/feeder-preloader.js');
    copy($source.'/motivational-quotes.json', $data.'/motivational-quotes.json');
}

echo "Copied Feeder branding assets to portal public directories.\n";
