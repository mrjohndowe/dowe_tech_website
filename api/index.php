<?php
/** API index: lists the available JSON endpoints (documented in docs/API.md). */
declare(strict_types=1);
require __DIR__ . '/_boot.php';
json_out(['ok' => true, 'name' => company_name(), 'version' => app_version(), 'openapi' => '/?api=schema', 'base_url' => 'https://tech.mrjohndowe.com', 'authentication' => ['header' => 'X-API-Key', 'scopes' => ['booking.write', 'calendar.read']], 'endpoints' => [
    'auth.php' => 'POST login/logout, GET me/csrf', 'services.php' => 'GET public services', 'requests.php' => 'GET status, POST create', 'employees.php' => 'GET public employee profiles',
    'appointments.php' => 'GET slots/list, POST book', 'booking.php' => 'POST request appointment (booking.write key or CSRF)', 'calendar.php' => 'GET appointment calendar (calendar.read key or account)', 'messages.php' => 'Live chat (scope=chat)', 'notifications.php' => 'Authenticated notifications', 'reviews.php' => 'GET approved reviews, POST report',
    'webmaster.php' => 'GET ticket status, authenticated ticket updates', 'preferences.php' => 'Authenticated user preferences', 'theme.php' => 'Theme preference']]);
