<?php

declare(strict_types=1);

/**
 * Framework DEFAULT settings of {@see DDD\Infrastructure\Untrusted\SvgRasterizer} (an SVG from outside rendered to PNG
 * by rsvg-convert). Read per key with `Config::getSetting('Common.SvgRasterizer.<key>')`: an application sets
 * a key in its own `config/app/Common/SvgRasterizer.php` (or a stage file
 * `config/app/@stages/<APP_STAGE>/Common/SvgRasterizer.php`); a key it leaves out keeps this default.
 */
return [
    // absolute path or plain name of rsvg-convert (the tool is told by the file name; resvg is refused);
    // null = rsvg-convert on the PATH. Nothing is rendered without prlimit (the memory cap)
    'binaryPath' => null,
    // seconds the renderer may run (the process group is killed after it)
    'timeoutSeconds' => 10,
    // address space of the renderer in bytes (applied where prlimit exists)
    'addressSpaceBytes' => 1073741824,
    // largest SVG accepted, after inflating an .svgz
    'maxSvgBytes' => 5242880,
    // largest edge a caller may ask for, in pixels
    'maxEdgePixels' => 4096,
    // largest PNG read back from the renderer
    'maxPngBytes' => 33554432,
];
