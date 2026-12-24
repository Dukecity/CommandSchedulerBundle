#!/usr/bin/env php
<?php

/*
 * Downloads the third-party assets listed in Resources/vendor-assets.json into Resources/public and records their
 * SHA-256 (checked by Tests/Resources/VendorAssetsTest).
 *
 * Update a library: change its "version" in the manifest and remove the "sha256" of its files, run this script, check
 * the GUI, commit both.
 *
 * A file with a "sha256" must match it: a published version never changes, so another content means that the source
 * was tampered with (or that the "sha256" of the old version is still there). Nothing is written then.
 *
 *     php bin/update-vendor-assets.php            # download all
 *     php bin/update-vendor-assets.php --check    # only compare the files with the manifest
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$manifestFile = $root.'/Resources/vendor-assets.json';
$publicDir = $root.'/Resources/public/';
$check = in_array('--check', $argv, true);

$manifest = json_decode((string) file_get_contents($manifestFile), true, 512, JSON_THROW_ON_ERROR);
$failed = false;
$downloads = [];

foreach ($manifest['vendor'] as $path => &$asset) {
    $file = $publicDir.$path;

    if ($check) {
        $ok = is_file($file) && hash_file('sha256', $file) === ($asset['sha256'] ?? null);
        $failed = $failed || !$ok;
        printf("%s %s\n", $ok ? 'ok     ' : 'CHANGED', $path);
        continue;
    }

    $url = str_replace('{version}', $asset['version'], $asset['source']);
    $content = @file_get_contents($url);

    if (false === $content || '' === $content) {
        fwrite(STDERR, sprintf("Could not download %s\n", $url));
        exit(1);
    }

    // source maps are not shipped: don't let the browser request them
    if (str_ends_with($path, '.css') || str_ends_with($path, '.js')) {
        $content = preg_replace('~\R?/[*/]# sourceMappingURL=\S+(?: \*/)?\s*$~', "\n", $content);
    }

    $hash = hash('sha256', $content);

    if (isset($asset['sha256']) && $asset['sha256'] !== $hash) {
        fwrite(STDERR, sprintf(
            "%s: the content of %s does not match the manifest\n  expected %s\n  got      %s\n",
            $path, $url, $asset['sha256'], $hash
        ));
        $failed = true;
        continue;
    }

    $asset['sha256'] = $hash;
    $downloads[$path] = $content;
}
unset($asset);

if ($failed && !$check) {
    fwrite(STDERR, "Nothing was written. New version? Remove the \"sha256\" of its files in the manifest first.\n");
}

if ($check || $failed) {
    exit($failed ? 1 : 0);
}

// only after every file was checked
foreach ($downloads as $path => $content) {
    $file = $publicDir.$path;
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0775, true);
    }
    file_put_contents($file, $content);

    printf("%s %s %s\n", $path, $manifest['vendor'][$path]['version'], $manifest['vendor'][$path]['sha256']);
}

file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
