<?php

declare(strict_types=1);

/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace FSFramework\Core\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Plain 404 for a static file that does not exist.
 *
 * The web server sends every path that is not a file to index.php. Without
 * this gate a missing /view/img/x.png reached the ?page= dispatch, which
 * answered with a relative redirect to the user's home page: the browser
 * resolved it as /view/img/index.php?page=... and reported a misleading 404
 * for that page instead of the missing file.
 *
 * Only asset directories are covered: plugin routes may legitimately end in an
 * extension elsewhere (/openapi.json, /apple-touch-icon.png).
 */
final class MissingAssetGate
{
    private const ASSET_PATH = '~^/(?:view|themes|plugins|images|imgs)/.+\.'
        . '(?:css|js|mjs|map|png|jpe?g|gif|svg|webp|avif|ico|bmp|woff2?|ttf|otf|eot)$~i';

    /**
     * Assumes the web server already served the files that do exist.
     */
    public function intercept(Request $request): ?Response
    {
        if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)
            || preg_match(self::ASSET_PATH, $request->getPathInfo()) !== 1) {
            return null;
        }

        $response = new Response("404 Not Found\n", 404, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            // The file may appear later (a deploy, an uploaded image).
            'Cache-Control' => 'no-store',
        ]);

        return $response->prepare($request);
    }
}
