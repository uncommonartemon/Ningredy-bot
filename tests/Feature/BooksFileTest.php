<?php

namespace Tests\Feature;

use App\Ai\Agents\ServerAssistantAgent;
use App\Ai\Tools\SendBooks;
use App\Filament\Resources\Purchases\Pages\ListPurchases;
use App\Filament\Resources\Sales\Pages\ListSales;
use App\Filament\Resources\StockUnits\Pages\ListStockUnits;
use App\Jobs\SendBooksFile;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Catalog\BooksFile;
use App\Services\Catalog\Sales;
use App\Services\Catalog\StockUnits;
use ArrayObject;
use Filament\Facades\Filament;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Tools\Request;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Decision of 2026-12-22: the books as a file are one file, whoever asks for it - the buttons of the admin's lists or the
 * chat. The chat may ask for a period and for units of one state, and the file goes to the chat that asked.
 */
class BooksFileTest extends TestCase
{
    use RefreshDatabase;

    private const string BOM = "\xEF\xBB\xBF";

    /**
     * The files of `books()`, written out by hand: the headings, then a line per unit. Money has a decimal comma, as a table
     * that splits by semicolons reads it (decision of 2026-12-30); days, codes and quantities stay as they are.
     */
    private const array UNITS = [
        'code;product;sku;serial_number;status;purchase_price;purchased_at;supplier;purchase_document;sold_price;sold_at;currency;note;entered_at;written_off_at;write_off_reason',
        'U-000001;"Kingston Fury 16 GB";KF-16;S1;sold;700,00;2026-10-05;Distributor;"FV 2026/1";950,00;"2026-11-30 23:30";CZK;;2026-10-05;;',
        'U-000002;"Kingston Fury 16 GB";KF-16;S2;in_stock;700,00;2026-10-05;Distributor;"FV 2026/1";;;CZK;"box opened; label ""B""";2026-10-05;;',
        'U-000003;"Kingston Fury 16 GB";KF-16;;sold;;;;;900,00;"2026-11-30 23:30";CZK;;2026-11-10;;',
        'U-000004;"Samsung PM9A1";;;sold;60,00;2026-11-09;;;55,00;"2026-12-01 00:10";EUR;;2026-11-10;;',
        'U-000005;"Samsung PM9A1";;;written_off;60,00;2026-11-09;;;;;EUR;;2026-11-10;"2026-12-02 00:00";разбит',
    ];

    private const array SALES = [
        'sale;sold_at;buyer;buyer_contact;payment;document;unit;product;serial_number;purchase_price;sold_price;profit;currency;note',
        'S-000001;"2026-11-30 23:30";"Ivan Novák";"+420 777 000 111";cash;2026-114;U-000001;"Kingston Fury 16 GB";S1;700,00;950,00;250,00;CZK;"picked up'."\n".'in person"',
        'S-000001;"2026-11-30 23:30";"Ivan Novák";"+420 777 000 111";cash;2026-114;U-000003;"Kingston Fury 16 GB";;;900,00;;CZK;"picked up'."\n".'in person"',
        'S-000002;"2026-12-01 00:10";;;;;U-000004;"Samsung PM9A1";;60,00;55,00;-5,00;EUR;',
    ];

    /** Whether Telegram takes the documents it is sent. */
    private bool $documentsTaken = true;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.allowed_user_ids' => ['12345']]);
    }

    public function test_the_admins_downloads_hold_every_unit_and_every_sale(): void
    {
        $this->books();
        $this->admin();

        $units = self::BOM.implode("\n", self::UNITS)."\n";
        foreach ([ListStockUnits::class, ListPurchases::class] as $page) {
            Livewire::test($page)->callAction('download')->assertFileDownloaded('stock-units-2026-12-22.csv', $units, 'text/csv; charset=UTF-8');
        }
        Livewire::test(ListSales::class)->callAction('download')
            ->assertFileDownloaded('sales-2026-12-22.csv', self::BOM.implode("\n", self::SALES)."\n", 'text/csv; charset=UTF-8');
    }

    public function test_a_period_and_a_state_narrow_the_file_by_the_day_its_rows_tell_of(): void
    {
        $this->books();
        $november = [Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30')];

        // Both days are whole: a deal of the last evening of November is in, one ten minutes after midnight is not.
        $this->assertSame([self::SALES[0], self::SALES[1], self::SALES[2]], $this->lines(new BooksFile(BooksFile::SALES, ...$november)));
        $this->assertSame([self::SALES[0], self::SALES[3]], $this->lines(new BooksFile(BooksFile::SALES, Carbon::parse('2026-12-01'))));
        $this->assertSame([self::SALES[0], self::SALES[1], self::SALES[2]], $this->lines(new BooksFile(BooksFile::SALES, null, Carbon::parse('2026-11-30'))));

        // The items of a period are the ones that came in it, whatever became of them: that is the history of purchases.
        // An item whose purchase nobody wrote came on the day it was entered.
        $this->assertSame([self::UNITS[0], self::UNITS[3], self::UNITS[4], self::UNITS[5]], $this->lines(new BooksFile(BooksFile::STOCK_UNITS, ...$november)));
        // Of one state they are the ones it happened to in the period.
        $this->assertSame([self::UNITS[0], self::UNITS[2]], $this->lines(new BooksFile(BooksFile::STOCK_UNITS, status: StockUnit::IN_STOCK)));
        $this->assertSame([self::UNITS[0], self::UNITS[1], self::UNITS[3]], $this->lines(new BooksFile(BooksFile::STOCK_UNITS, ...$november, status: StockUnit::SOLD)));
        $this->assertSame([self::UNITS[0], self::UNITS[5]], $this->lines(new BooksFile(BooksFile::STOCK_UNITS, Carbon::parse('2026-12-01'), null, StockUnit::WRITTEN_OFF)));
        $this->assertSame([self::UNITS[0]], $this->lines(new BooksFile(BooksFile::STOCK_UNITS, ...$november, status: StockUnit::WRITTEN_OFF)));

        // The name says what is inside, so a file of one month is not taken for the whole book.
        $this->assertSame(['sales-2026-11-01_2026-11-30.csv', 'stock-units-written-off-from-2026-12-01.csv', 'stock-units-in-stock-2026-12-22.csv', 'sales-until-2026-11-30.csv'], [
            (new BooksFile(BooksFile::SALES, ...$november))->name(),
            (new BooksFile(BooksFile::STOCK_UNITS, Carbon::parse('2026-12-01'), null, StockUnit::WRITTEN_OFF))->name(),
            (new BooksFile(BooksFile::STOCK_UNITS, status: StockUnit::IN_STOCK))->name(),
            (new BooksFile(BooksFile::SALES, null, $november[1]))->name(),
        ]);
    }

    /** Names come from outside the shop too, and the file is opened in a table on the shop's own computer (OWASP, «CSV Injection»). */
    public function test_a_name_or_a_note_that_looks_like_a_formula_stays_text_in_the_table(): void
    {
        $this->travelTo('2026-12-22 09:15:00');
        $memory = $this->variant('=HYPERLINK("https://example.com")', '@SUM(A1)', 100, 'CZK');
        app(StockUnits::class)->receive($memory, 1, ['purchase_price' => 120, 'purchased_at' => '2026-12-21', 'supplier' => "-1+cmd|' /C calc'!A0"], ['+S1']);
        app(Sales::class)->record(['a' => ['variant_id' => $memory->id, 'quantity' => 1, 'price' => 100]],
            ['buyer_name' => '+1+SUM(A1)', 'buyer_contact' => '+420 777 000 111', 'payment_method' => Sale::CASH, 'note' => 'label 24\\";=1+1']);

        // A phone and a loss begin with the same signs and stay what they are: a number is counted, a phone is read. A quote in a
        // note does not end its cell, whatever stands before it.
        $this->assertSame([self::SALES[0], 'S-000001;"2026-12-22 09:15";\'+1+SUM(A1);"+420 777 000 111";cash;;U-000001;"\'=HYPERLINK(""https://example.com"")";'
            .'\'+S1;120,00;100,00;-20,00;CZK;"label 24\\"";=1+1"'], $this->lines(new BooksFile(BooksFile::SALES)));
        $this->assertSame([self::UNITS[0], 'U-000001;"\'=HYPERLINK(""https://example.com"")";\'@SUM(A1);\'+S1;sold;120,00;2026-12-21;"\'-1+cmd|\' /C calc\'!A0";;'
            .'100,00;"2026-12-22 09:15";CZK;;2026-12-22;;'], $this->lines(new BooksFile(BooksFile::STOCK_UNITS)));
    }

    public function test_the_chat_that_asked_gets_the_file_the_admin_downloads_and_nothing_stays_on_the_disk(): void
    {
        $this->books();
        $sent = $this->telegram();
        // The headings are the books' own words, whatever language the bot or the admin is read in.
        app()->setLocale('uk');

        $all = $this->send(['book' => 'stock_units'], $this->message('-100500'));

        $this->assertSame([true, true, 'stock-units-2026-12-22.csv', 5, null, null], [$all['ok'], $all['on_its_way'], $all['file'], $all['rows'], $all['from'], $all['until']]);
        $this->assertCount(1, $sent);
        // To the chat the message came from, a group's included, not to the person's own.
        $this->assertStringEndsWith('/sendDocument', $sent[0]['url']);
        $this->assertMatchesRegularExpression('/name="chat_id"\r\n(?:[^\r]+\r\n)*\r\n-100500\r\n/', $sent[0]['body']);
        $this->assertStringContainsString('filename="stock-units-2026-12-22.csv"', $sent[0]['body']);
        $this->assertStringContainsString(self::BOM.implode("\n", self::UNITS)."\n\r\n", $sent[0]['body']);
        $this->assertStringContainsString('Склад: все штуки, и ушедшие тоже. Строк: 5.', $sent[0]['body']);

        $november = $this->send(['book' => 'sales', 'from' => '2026-11-30', 'until' => '2026-11-01']);
        $this->assertSame(['sales-2026-11-01_2026-11-30.csv', 2, '2026-11-01', '2026-11-30', 'sold'],
            [$november['file'], $november['rows'], $november['from'], $november['until'], $november['days_of']]);
        $this->assertStringContainsString(self::BOM.implode("\n", array_slice(self::SALES, 0, 3))."\n\r\n", $sent[1]['body']);
        $this->assertStringContainsString('Продажи, с 01.11.2026 по 30.11.2026. Строк: 2.', $sent[1]['body']);
        $this->assertMatchesRegularExpression('/name="chat_id"\r\n(?:[^\r]+\r\n)*\r\n12345\r\n/', $sent[1]['body']);

        $this->send(['book' => 'stock_units', 'status' => 'written_off', 'from' => '2026-12-01']);
        $this->assertStringContainsString('Склад: списанные штуки, списаны с 01.12.2026. Строк: 1.', $sent[2]['body']);
        $this->assertSame([], $this->filesLeft());
    }

    public function test_one_message_sends_the_file_once_and_what_cannot_be_told_is_asked_about(): void
    {
        $this->books();
        Queue::fake();
        $message = $this->message();

        $first = $this->send(['book' => 'sales', 'from' => '2026-11-01', 'until' => '2026-11-30'], $message);
        $this->assertSame($first, $this->send(['book' => 'sales', 'from' => '2026-11-01', 'until' => '2026-11-30'], $message));
        Queue::assertPushed(SendBooksFile::class, 1);
        Queue::assertPushed(SendBooksFile::class, fn (SendBooksFile $job): bool => $job->updateId === $message->id && $job->books->name() === 'sales-2026-11-01_2026-11-30.csv');
        // Two books asked for in one message are two files.
        $this->assertTrue($this->send(['book' => 'stock_units'], $message)['ok']);
        Queue::assertPushed(SendBooksFile::class, 2);

        foreach ([
            'nothing_to_send' => ['book' => 'sales', 'from' => '2025-11-01', 'until' => '2025-11-30'],
            'wrong_day' => ['book' => 'sales', 'from' => '2026-11-31'],
            'unknown_status' => ['book' => 'sales', 'status' => 'sold'],
            'unknown_book' => ['book' => 'customers'],
        ] as $reason => $asked) {
            $refused = $this->send($asked);
            $this->assertSame([false, false, $reason], [$refused['ok'], $refused['on_its_way'], $refused['problems'][0]['reason']]);
        }
        // Words instead of a day would be read as some day of this month.
        $this->assertSame('wrong_day', $this->send(['book' => 'sales', 'from' => 'november'])['problems'][0]['reason']);
        $this->assertSame([false, false], [($stranger = $this->send(['book' => 'sales'], $this->message(user: '999')))['ok'], $stranger['on_its_way']]);
        Queue::assertPushed(SendBooksFile::class, 2);

        $agent = new ServerAssistantAgent($message);
        // The assistant is told the day it is: a month named without a year is counted from it.
        $this->assertStringContainsString('Today is 2026-12-22', (string) collect($agent->tools())->first(fn (object $tool): bool => $tool instanceof SendBooks)?->description());
        $this->assertStringContainsString('«выгрузи склад», «закупки в эксель» - are SendBooks', preg_replace('/\s+/', ' ', (string) $agent->instructions()));
    }

    public function test_the_file_is_not_sent_to_whoever_lost_the_access_and_a_failure_is_told_to_the_chat(): void
    {
        $this->books();
        $message = $this->message();
        $sent = $this->telegram();

        config(['services.telegram.allowed_user_ids' => ['777']]);
        SendBooksFile::dispatchSync($message->id, new BooksFile(BooksFile::SALES));
        $this->assertCount(0, $sent);

        config(['services.telegram.allowed_user_ids' => ['12345']]);
        $this->documentsTaken = false;
        SendBooksFile::dispatchSync($message->id, new BooksFile(BooksFile::SALES));
        $this->assertCount(2, $sent);
        $this->assertStringEndsWith('/sendMessage', $sent[1]['url']);
        $this->assertStringContainsString('sales-2026-12-22.csv', $sent[1]['body']);
        $this->assertStringContainsString('отправить не удалось', json_decode($sent[1]['body'], true)['text']);
        $this->assertSame([], $this->filesLeft());
    }

    /** @return list<string> the file's lines, a note of two lines in one of them */
    private function lines(BooksFile $books): array
    {
        $out = fopen('php://memory', 'w+b');
        $this->assertSame($books->rows(), $books->write($out));
        rewind($out);
        $file = (string) stream_get_contents($out);
        fclose($out);
        $this->assertStringStartsWith(self::BOM, $file);

        return explode("\0", str_replace(["\nin person", "\n", "\1"], ["\1", "\0", "\nin person"], rtrim(substr($file, 3), "\n")));
    }

    /**
     * What goes to Telegram, read while it is being sent: the file is gone afterwards.
     *
     * @return ArrayObject<int, array{url: string, body: string}>
     */
    private function telegram(): ArrayObject
    {
        $sent = new ArrayObject;
        Http::fake(function (ClientRequest $request) use ($sent): PromiseInterface {
            $sent[] = ['url' => $request->url(), 'body' => $request->body()];

            return $this->documentsTaken || ! str_ends_with($request->url(), '/sendDocument')
                ? Http::response(['ok' => true, 'result' => ['message_id' => 5]]) : Http::response(['ok' => false, 'description' => 'Bad Request'], 400);
        });

        return $sent;
    }

    /** @return list<string> */
    private function filesLeft(): array
    {
        return File::isDirectory(storage_path('app/books')) ? File::directories(storage_path('app/books')) : [];
    }

    private function message(string $chat = '12345', string $user = '12345'): TelegramUpdate
    {
        return TelegramUpdate::query()->create(['update_id' => 99400 + TelegramUpdate::query()->count(), 'telegram_user_id' => $user,
            'chat_id' => $chat, 'text' => 'the books as a file', 'payload' => [], 'status' => 'processing']);
    }

    /** @return array<string, mixed> */
    private function send(array $arguments, ?TelegramUpdate $message = null): array
    {
        return json_decode((string) (new SendBooks($message ?? $this->message()))->handle(new Request($arguments)), true);
    }

    /**
     * Three modules and two drives, bought in two months: two modules sold on the last evening of November, a drive on the
     * first night of December, a drive written off, a module still on the shelf. The drives' product is no longer in the catalog.
     */
    private function books(): void
    {
        $this->travelTo('2026-10-05 10:00:00');
        $memory = $this->variant('Kingston Fury 16 GB', 'KF-16', 1000, 'CZK');
        app(StockUnits::class)->receive($memory, 2, ['purchase_price' => 700, 'purchased_at' => '2026-10-05', 'supplier' => 'Distributor',
            'purchase_document' => 'FV 2026/1'], ['S1', 'S2']);
        $memory->stockUnits()->where('serial_number', 'S2')->sole()->update(['note' => 'box opened; label "B"']);
        $this->travelTo('2026-11-10 18:45:00');
        // Nobody wrote what this one cost or when it came: it is known by the day it was entered.
        [$third] = app(StockUnits::class)->receive($memory->fresh(), 1);
        $drives = $this->variant('Samsung PM9A1', null, 50, 'EUR');
        app(StockUnits::class)->receive($drives, 2, ['purchase_price' => 60, 'purchased_at' => '2026-11-09']);
        $memoryUnits = $memory->stockUnits()->orderBy('id')->get();
        $driveUnits = $drives->stockUnits()->orderBy('id')->get();
        $this->travelTo('2026-12-01 09:00:00');
        app(Sales::class)->record([
            'a' => ['variant_id' => $memory->id, 'quantity' => 1, 'price' => 950, 'unit_ids' => [$memoryUnits[0]->id]],
            'b' => ['variant_id' => $memory->id, 'quantity' => 1, 'price' => 900, 'unit_ids' => [$third->id]],
        ], ['buyer_name' => 'Ivan Novák', 'buyer_contact' => '+420 777 000 111', 'payment_method' => Sale::CASH, 'document' => '2026-114',
            'note' => "picked up\nin person", 'sold_at' => '2026-11-30 23:30:00']);
        app(Sales::class)->record(['a' => ['variant_id' => $drives->id, 'quantity' => 1, 'price' => 55, 'unit_ids' => [$driveUnits[0]->id]]],
            ['sold_at' => '2026-12-01 00:10:00']);
        $this->travelTo('2026-12-03 12:00:00');
        app(StockUnits::class)->writeOff($driveUnits[1], ['at' => '2026-12-02', 'reason' => 'разбит']);
        $drives->product->delete();
        $this->travelTo('2026-12-22 09:15:00');
    }

    private function variant(string $title, ?string $sku, int $price, string $currency): ProductVariant
    {
        $product = Product::query()->create(['title' => $title, 'category_id' => Category::query()->where('slug', 'laptops')->value('id'),
            'product_type' => 'component', 'status' => 'published', 'is_active' => true, 'published_at' => now()]);

        return $product->variants()->create(['condition' => 'used', 'price' => $price, 'currency' => $currency, 'quantity' => 0, 'sku' => $sku,
            'stock_status' => 'out_of_stock', 'is_default' => true, 'is_active' => true]);
    }

    private function admin(): void
    {
        config(['services.admin.name' => 'ningredy']);
        $this->actingAs(User::factory()->create(['name' => 'ningredy', 'is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
    }
}
