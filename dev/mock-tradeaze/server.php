<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 *
 * Local stand-in for the Tradeaze API, for dev and CI only.
 *
 * Two things make this more than a static fixture:
 *
 * 1. Quote responses are generated RELATIVE TO NOW. GetDeliveryQuoteWithout
 *    Pickup::parseResponse() filters options on isAvailable, compares now
 *    against cutOffTime (plus the configured cutoff buffer) and derives the
 *    method code suffix from windowStart. A fixture with fixed dates silently
 *    yields zero methods, the carrier returns false, and the failure looks
 *    like a broken fixture rather than stale test data.
 * 2. Every request is appended to requests.log, so a test can assert on the
 *    OUTGOING payload — the pickup postcode, item dimensions and weight —
 *    not merely that something came back.
 */
declare(strict_types=1);

const LOG_FILE = '/var/log/mock-tradeaze/requests.log';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$raw = file_get_contents('php://input') ?: '';

header('Content-Type: application/json');

// A control endpoint so tests can read and reset the request log. Not itself
// logged, or the compose healthcheck would fill the log every few seconds.
if ($path === '/__requests') {
    if ($method === 'DELETE') {
        @unlink(LOG_FILE);
        echo json_encode(['cleared' => true]);
        return;
    }
    $lines = is_readable(LOG_FILE) ? array_filter(explode("\n", (string) file_get_contents(LOG_FILE))) : [];
    echo json_encode(array_map(static fn (string $l): mixed => json_decode($l, true), array_values($lines)));
    return;
}

@mkdir(dirname(LOG_FILE), 0777, true);
@file_put_contents(
    LOG_FILE,
    json_encode([
        'at'     => gmdate('c'),
        'method' => $method,
        'path'   => $path,
        'apiKey' => $_SERVER['HTTP_X_API_KEY'] ?? null,
        'body'   => json_decode($raw, true) ?? $raw,
    ], JSON_UNESCAPED_SLASHES) . "\n",
    FILE_APPEND
);

/**
 * Build one vehicle option a fixed number of minutes from now.
 *
 * @param string $id
 * @param string $displayName
 * @param int $windowStartInMinutes
 * @param float $price
 * @return array
 */
function option(string $id, string $displayName, int $windowStartInMinutes, float $price): array
{
    $windowStart = new DateTimeImmutable("+{$windowStartInMinutes} minutes", new DateTimeZone('UTC'));
    // Comfortably in the future so the cutoff comparison (plus buffer) passes.
    $cutOff = new DateTimeImmutable('+6 hours', new DateTimeZone('UTC'));

    return [
        'id'            => $id,
        'displayName'   => $displayName,
        'isAvailable'   => true,
        'deliveryDate'  => $windowStart->format('Y-m-d'),
        'windowStart'   => $windowStart->format('Y-m-d\TH:i:s.v\Z'),
        'cutOffTime'    => ['timestamp' => $cutOff->format('Y-m-d\TH:i:s.v\Z')],
        'deliveryPrice' => ['amount' => $price],
        'serviceCharge' => ['amount' => 1.50],
    ];
}

if (str_starts_with($path, '/v1/deliveries/quote')) {
    if (($_SERVER['HTTP_X_API_KEY'] ?? '') === '') {
        http_response_code(401);
        echo json_encode(['error' => ['message' => 'Invalid API key']]);
        return;
    }

    echo json_encode([
        'cheapestAvailableVehicleOptions' => [
            option('MOCK_BIKE', 'Mock Bike Courier', 120, 6.50),
            option('MOCK_VAN', 'Mock Small Van', 240, 14.00),
        ],
    ]);
    return;
}

if (str_starts_with($path, '/v1/deliveries')) {
    echo json_encode([
        'deliveryId'  => 'MOCK-DELIVERY-0001',
        'orderId'     => 'MOCK-ORDER-0001',
        'status'      => 'CONFIRMED',
        'trackingUrl' => 'http://tradeaze-mock/track/MOCK-DELIVERY-0001',
    ]);
    return;
}

http_response_code(404);
echo json_encode(['error' => ['message' => "No mock route for {$method} {$path}"]]);
