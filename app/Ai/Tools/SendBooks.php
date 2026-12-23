<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Concerns\RecordsOperations;
use App\Exceptions\RefusedInTheChat;
use App\Jobs\SendBooksFile;
use App\Models\StockUnit;
use App\Models\TelegramUpdate;
use App\Services\Catalog\BooksFile;
use App\Services\Telegram\TelegramDatabaseOperator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * The books as a file in the chat (decision of 2026-12-22): «пришли продажи за ноябрь файлом», «выгрузи склад». The file is the
 * one the admin's «Скачать CSV» gives (`BooksFile`), for a period and a state when they were named. A job writes it and
 * sends it to the chat the message came from; a period with nothing in it is told in words instead of an empty file.
 */
class SendBooks implements Tool
{
    use RecordsOperations;

    public function __construct(private readonly TelegramUpdate $update) {}

    public function description(): Stringable|string
    {
        return 'The shop\'s books as a CSV file sent to this chat («пришли продажи за ноябрь файлом», «выгрузи склад», «закупки за октябрь в эксель»): the file '
            .'«Скачать CSV» gives in the admin. book=sales - a row for every item of every sale: the sale, its day, buyer, payment and paper, the item, what it '
            .'was bought and sold for, the profit. book=stock_units - a row for every item the shop had, those that left included, with its purchase, sale and '
            .'write-off: «склад», «закупки». status only when one state was asked for: in_stock («остатки», «что в наличии»), sold, written_off («списанное»). '
            .'from and until, both days whole, only when a period was named: sales and sold items by the day of the sale, written off ones by that day, the '
            .'rest by the day they came. Today is '.now()->toDateString().'; a month named without a year is the last one that has begun. The file comes as a '
            .'message of its own: say that it is on its way, for which days and how many rows, and put none of its rows into the answer. A question about the '
            .'numbers («сколько заработали») is answered from the tables, without a file. With `problems` nothing is sent.';
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            app(TelegramDatabaseOperator::class)->assertAuthorized($this->update);
            $books = self::asked($request);

            // Keyed by the message and what it asked: handled twice, it sends the file once.
            return $this->json($this->recordOperation($this->update, class_basename(self::class), 'send_books', ['book' => $books->book,
                'from' => $books->from?->toDateString(), 'until' => $books->until?->toDateString(), 'status' => $books->status],
                function () use ($books): array {
                    $rows = $books->rows();
                    if ($rows === 0) {
                        throw RefusedInTheChat::because('nothing_to_send', 'The books have no such rows, so there is no file. Say so, with the days it was looked for.',
                            ['from' => $books->from?->toDateString(), 'until' => $books->until?->toDateString()]);
                    }
                    SendBooksFile::dispatch($this->update->id, $books)->afterCommit();

                    return ['on_its_way' => true, 'file' => $books->name(), 'rows' => $rows, 'from' => $books->from?->toDateString(),
                        'until' => $books->until?->toDateString(), 'days_of' => $books->event()];
                }));
        } catch (RefusedInTheChat $refused) {
            return $this->json(['ok' => false, 'on_its_way' => false, 'problems' => $refused->problems]);
        } catch (Throwable $exception) {
            return $this->json(['ok' => false, 'on_its_way' => false, 'error' => mb_substr($exception->getMessage(), 0, 800)]);
        }
    }

    /** The file that was asked for; what cannot be told is asked about, never sent as something else. */
    private static function asked(Request $request): BooksFile
    {
        $book = $request->string('book')->toString();
        if (! in_array($book, BooksFile::BOOKS, true)) {
            throw RefusedInTheChat::because('unknown_book', 'book is one of: '.implode(', ', BooksFile::BOOKS).'.');
        }
        $status = $request->string('status')->toString() ?: null;
        if ($status !== null && ($book === BooksFile::SALES || ! in_array($status, StockUnit::STATUSES, true))) {
            throw RefusedInTheChat::because('unknown_status', 'status narrows stock_units and is one of: '.implode(', ', StockUnit::STATUSES).'; sales are given without it.',
                ['status' => $status]);
        }
        $days = [self::day($request->string('from')->toString()), self::day($request->string('until')->toString())];
        // A period named backwards is the same period, as on the page of the books.
        if ($days[0] !== null && $days[1] !== null && $days[0]->gt($days[1])) {
            $days = array_reverse($days);
        }

        return new BooksFile($book, $days[0], $days[1], $status);
    }

    /** A day as YYYY-MM-DD, or none; anything else would be read as some other day without a word. */
    private static function day(string $said): ?Carbon
    {
        $said = trim($said);
        if ($said === '') {
            return null;
        }
        $day = Carbon::canBeCreatedFromFormat($said, '!Y-m-d') ? Carbon::createFromFormat('!Y-m-d', $said) : null;

        return $day?->toDateString() === $said ? $day
            : throw RefusedInTheChat::because('wrong_day', 'This is no day of the calendar. Give it as YYYY-MM-DD; when the person\'s words do not tell which, ask.', ['day' => $said]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'book' => $schema->string()->enum(BooksFile::BOOKS)->required(),
            'from' => $schema->string()->max(10)->description('The first day of the period, YYYY-MM-DD. Omit for all of it.'),
            'until' => $schema->string()->max(10)->description('The last day of the period, YYYY-MM-DD. Omit for up to now.'),
            'status' => $schema->string()->enum(StockUnit::STATUSES)->description('For stock_units: only the items in this state. Omit for all of them.'),
        ];
    }
}
