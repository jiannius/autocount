<?php

use Illuminate\Http\Client\RequestException;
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
    'outage inside the envelope' => ['Exception on Get AR Invoice Record : '.SQL_OUTAGE],
    'lost server inside the envelope' => ['Exception on Get AR Invoice Record : The server was not found'],
    'login inside the envelope' => ['Exception on Get AR Invoice Record : Login failed, user not found'],
    'inner exception inside the envelope' => ['Exception on Get AR Invoice Record : NullReferenceException: object not found'],
    'missing server, named' => ["Server 'BOOK' not found"],
    'account book of several words' => ['Account Book My Company not found'],
    'quoted account book holding a colon' => ["Account Book 'C:\\data\\BOOK' not found"],
    'account book of several words, enveloped' => ['Exception on Get AR Invoice Record : Account Book My Company Sdn. Bhd. was not found'],
    'sql object' => ['SqlException: stored procedure not found'],
    'crash' => ['NullReferenceException: object not found'],
    'crash inside a lookup' => ["Exception on Get AR Invoice Record : Could not load type. Type not found."],
    'missing method' => ["Method not found: 'Void X.Y()'."],
    'missing data source' => ['Data source name not found and no default driver specified'],
    'missing host' => ['Host not found'],
    'missing account book' => ['Account Book not found'],
    'missing database, unnamed' => ['Database not found'],
    'missing connection string' => ["Connection string 'Main' was not found"],
    'database that will not open' => ['Cannot open database "BOOK": not found'],
    'quoted account book' => ["Account Book 'BOOK' not found"],
    'named account book' => ['Account book BOOK was not found'],
    'quoted database with a space' => ["Database 'My Book' not found"],
    'bracketed database' => ['Database [BOOK] not found'],
    'database name' => ["Database name 'BOOK' not found"],
    'named connection string' => ["Connection string named 'Main' was not found"],
    'missing file' => ['File not found.'],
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
    // a miss inside Autocount's own envelope is still a miss
    'envelope, not found' => ['Exception on Get AR Invoice Record : Record not found'],
    'envelope naming an account book' => ['Exception on Get Account Book Record : Record not found'],
    'server, but not what is missing' => ['Record not found on this server'],
    // how a read that matches nothing is answered, odd as it looks
    'required property' => ["Required property 'AccNo' not found."],
    'required property, in JSON' => ["Required property 'AccNo' not found in JSON. Path '[0]'."],
    'account book, but not what is missing' => ['Cash book not found in this account book'],
    'database, but not what is missing' => ['Record not found in the database'],
    'connection, but not what is missing' => ['Debtor not found for this connection'],
]);

// Autocount's own "no such record" can come with a 4xx status
it('reads a 4xx carrying Autocount\'s not found answer as an empty list', function (string $read, int $status, string $message) {
    Http::fake(['*' => Http::response(['Status' => 'Fail', 'Message' => $message], $status)]);

    expect(autocount()->$read('X-1'))->toBe([]);
})->with('swallowing reads')->with([
    '400, no datarows' => [400, 'Get Cash Book Entry Record : The source contains no DataRows.'],
    '400, not found' => [400, 'Cash book not found'],
    '404, not found' => [404, 'Record not found'],
]);

it('does not read any other HTTP reply as a missing record', function (int $status, array|string $body, string $class) {
    // the login answers, so a 401 reaches the read again after the token is renewed
    Http::fake([
        '*/Server/Login' => Http::response([['JWTToken' => jwt(now()->addDays(7)->timestamp)]]),
        '*' => Http::response($body, $status),
    ]);

    expect(fn () => autocount()->getCashBooks('X-1'))->toThrow($class);
    expect(fn () => autocount()->getProjects('X-1'))->toThrow($class);
})->with([
    '400, the outage' => [400, ['Status' => 'Fail', 'Message' => SQL_OUTAGE], RequestException::class],
    '400, no Status' => [400, ['Message' => 'No resource was found: not found'], RequestException::class],
    '400, Status not Fail' => [400, ['Status' => 'Success', 'Message' => 'Record not found'], RequestException::class],
    '400, no Message' => [400, ['Status' => 'Fail'], RequestException::class],
    '400, Message not text' => [400, ['Status' => 'Fail', 'Message' => ['not found']], RequestException::class],
    '401, an auth refusal' => [401, ['Status' => 'Fail', 'Message' => 'User not found'], RequestException::class],
    '403, an auth refusal' => [403, ['Status' => 'Fail', 'Message' => 'Licence not found'], RequestException::class],
    '404, plain text' => [404, 'Not Found', RequestException::class],
    '404, HTML' => [404, '<html><h1>404 - File or directory not found.</h1></html>', RequestException::class],
    '500, Autocount shape' => [500, ['Status' => 'Fail', 'Message' => 'Record not found'], AutocountServerError::class],
]);

it('never reads an HTTP failure as a missing record', function (int $status, string $class) {
    Http::fake(['*' => Http::response('File or directory not found.', $status)]);

    expect(fn () => autocount()->getARInvoices('X-1'))->toThrow($class);
    expect(fn () => autocount()->getProjects('X-1'))->toThrow($class);
})->with([
    '404' => [404, RequestException::class],
    '500' => [500, AutocountServerError::class],
    '503' => [503, AutocountServerError::class],
]);

it('never reads a failed login as a missing record', function () {
    Cache::flush();

    Http::fake(['*/Server/Login' => Http::response('Not Found', 404)]);

    expect(fn () => autocount()->getARInvoices('X-1'))->toThrow(AutocountLoginFailed::class);
    expect(fn () => autocount()->getProjects('X-1'))->toThrow(AutocountLoginFailed::class);
});
