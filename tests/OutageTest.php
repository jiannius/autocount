<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Jiannius\Autocount\Exceptions\AutocountLoginFailed;
use Jiannius\Autocount\Exceptions\AutocountRefused;
use Jiannius\Autocount\Exceptions\AutocountServerError;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
    Cache::put('autocount_token_app-1', jwt(now()->addDays(3)->timestamp));
});

// Autocount's own reply when it cannot reach its database, typo included.
const SQL_OUTAGE = 'Critial Sql Exception (Number=2, Message=A network-related or instance-specific error occurred while establishing a connection to SQL Server. The server was not found or was not accessible. Verify that the instance name is correct and that SQL Server is configured to allow remote connections. (provider: Named Pipes Provider, error: 40 - Could not open a connection to SQL Server))';

// Every getX() that turns "not found" into an empty list
dataset('swallowing reads', [
    'getAPCNs', 'getAPDNs', 'getAPInvoices', 'getAPPayments', 'getARAPContraEntries',
    'getARCNs', 'getARDNs', 'getARInvoices', 'getARPayments', 'getARRefunds',
    'getCashBooks', 'getCreditNotes', 'getDebitNotes', 'getInvoices', 'getProjects',
    'getPurchaseInvoices', 'getTaxEntities',
]);

function fakeFail(string $message) : void
{
    Http::fake(['*' => Http::response(['Status' => 'Fail', 'Message' => $message])]);
}

it('throws the outage from callApi() as a refusal with the message untouched', function () {
    fakeFail(SQL_OUTAGE);

    $e = rescue(fn () => autocount()->callApi('Debtor/Get', 'POST'), fn ($e) => $e, report: false);

    expect($e)->toBeInstanceOf(AutocountRefused::class)
        ->and($e->getMessage())->toBe(SQL_OUTAGE)
        ->and(autocount()->isRecordNotFound($e))->toBeFalse();
});

it('never answers an empty list during an outage', function (string $read) {
    fakeFail(SQL_OUTAGE);

    expect(fn () => autocount()->$read('X-1'))->toThrow(AutocountRefused::class, SQL_OUTAGE);
})->with('swallowing reads');

it('does not read a failure as a missing record, whatever else it says', function (string $message) {
    fakeFail($message);

    expect(fn () => autocount()->getARInvoices('X-1'))->toThrow(AutocountRefused::class, $message);
    expect(fn () => autocount()->getProjects('X-1'))->toThrow(AutocountRefused::class, $message);
})->with([
    'server not found' => ['The server was not found or was not accessible.'],
    'server not found, short' => ['Server not found'],
    'network-related' => ['A network-related or instance-specific error occurred. Instance not found.'],
    'network path' => ['The network path was not found.'],
    'login failed' => ['Cannot open database "BOOK" requested by the login. The login failed. User not found.'],
    'login failed, short' => ['Login failed: user not found'],
    'database' => ['Database BOOK not found'],
    'timeout' => ['Execution Timeout Expired. Server process not found.'],
    'timed out' => ['The request timed out, record not found'],
    'deadlock' => ['Transaction was deadlocked on lock resources. Victim process not found.'],
    'connection' => ['Connection not found'],
    'cannot connect' => ['Unable to connect to the remote host: host not found'],
    'sql, no rows' => ['Sql Exception: The source contains no DataRows.'],
    'sql object' => ['SqlException: stored procedure not found'],
    'crash' => ['NullReferenceException: object not found'],
    'crash inside a lookup' => ["Exception on Get AR Invoice Record : Could not load type. Type not found."],
    'missing method' => ["Method not found: 'Void X.Y()'."],
    'missing data source' => ['Data source name not found and no default driver specified'],
    'missing host' => ['Host not found'],
    'missing account book' => ['Account Book not found'],
    'missing file' => ['File not found.'],
    'bad payload' => ["Required property 'AccNo' not found in JSON. Path '[0]'."],
    'timeout without not found' => ['Execution Timeout Expired.'],
    'login failed without not found' => ["Login failed for user 'sa'."],
]);

it('still reads the known absence wordings as an empty list', function (string $read, string $message) {
    fakeFail($message);

    expect(autocount()->$read('X-1'))->toBe([]);
})->with('swallowing reads')->with([
    'not found' => ['Record not found'],
    'no datarows' => ['Get Record : The source contains no DataRows.'],
    // Autocount calls a lookup with no hit an "Exception", so that word proves nothing
    'no datarows as an exception' => ['Exception on Get Cash Book Entry Record : The source contains no DataRows.'],
]);

it('never reads an HTTP failure as a missing record', function (int $status, string $class) {
    Http::fake(['*' => Http::response('File or directory not found.', $status)]);

    expect(fn () => autocount()->getARInvoices('X-1'))->toThrow($class);
    expect(fn () => autocount()->getProjects('X-1'))->toThrow($class);
})->with([
    '404' => [404, \Illuminate\Http\Client\RequestException::class],
    '500' => [500, AutocountServerError::class],
    '503' => [503, AutocountServerError::class],
]);

it('never reads a failed login as a missing record', function () {
    Cache::flush();

    Http::fake(['*/Server/Login' => Http::response('Not Found', 404)]);

    expect(fn () => autocount()->getARInvoices('X-1'))->toThrow(AutocountLoginFailed::class);
    expect(fn () => autocount()->getProjects('X-1'))->toThrow(AutocountLoginFailed::class);
});
