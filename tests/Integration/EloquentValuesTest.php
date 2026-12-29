<?php

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ManticoreEloquent\Eloquent\ManticoreModel;

/*
| The PHP values and Laravel features an application hands to a model.
*/

enum TicketPriority: int
{
    case Low = 1;
    case High = 2;
}

enum TicketState: string
{
    case Open = 'open';
    case Closed = 'closed';
}

class Ticket extends ManticoreModel
{
    use HasFactory;

    protected $table = 'tickets';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['priority' => TicketPriority::class, 'state' => TicketState::class, 'urgent' => 'boolean'];

    protected static function newFactory(): Factory
    {
        return TicketFactory::new();
    }
}

class TicketFactory extends Factory
{
    protected $model = Ticket::class;

    public function definition(): array
    {
        return ['title' => "it's broken", 'priority' => TicketPriority::Low, 'state' => TicketState::Open, 'urgent' => false];
    }
}

class TicketJob
{
    use SerializesModels;

    public function __construct(public mixed $tickets) {}
}

beforeEach(function () {
    try {
        DB::connection('manticore')->getPdo();
    } catch (Throwable $e) {
        $this->markTestSkipped('Manticore not reachable on the MySQL port: '.$e->getMessage());
    }

    $schema = Schema::connection('manticore');
    $schema->dropIfExists('tickets');
    $schema->create('tickets', function (Blueprint $table) {
        $table->text('title');
        $table->integer('priority');
        $table->string('state');
        $table->boolean('urgent');
    });
});

afterEach(function () {
    try {
        Schema::connection('manticore')->dropIfExists('tickets');
    } catch (Throwable) {
        // Nothing to clean up when the server is not reachable.
    }
});

it('filters, creates and updates with int and string enums', function () {
    Ticket::create(['id' => 1, 'title' => 'a', 'priority' => TicketPriority::Low, 'state' => TicketState::Open, 'urgent' => false]);
    Ticket::create(['id' => 2, 'title' => 'b', 'priority' => TicketPriority::High, 'state' => TicketState::Closed, 'urgent' => true]);

    expect(Ticket::where('priority', TicketPriority::High)->pluck('id')->all())->toBe([2])
        ->and(Ticket::where('state', TicketState::Open)->pluck('id')->all())->toBe([1])
        ->and(Ticket::whereIn('priority', [TicketPriority::High])->pluck('id')->all())->toBe([2])
        ->and(Ticket::whereIn('state', collect([TicketState::Closed]))->pluck('id')->all())->toBe([2])
        ->and(Ticket::where('priority', '>=', TicketPriority::Low)->count())->toBe(2);

    Ticket::where('id', 1)->update(['priority' => TicketPriority::High, 'state' => TicketState::Closed]);

    expect(Ticket::find(1)->priority)->toBe(TicketPriority::High)
        ->and(Ticket::find(1)->state)->toBe(TicketState::Closed);
});

it('filters and updates with booleans', function () {
    Ticket::factory()->create(['id' => 1, 'urgent' => true]);
    Ticket::factory()->create(['id' => 2]);

    expect(Ticket::where('urgent', true)->pluck('id')->all())->toBe([1])
        ->and(Ticket::where('urgent', false)->pluck('id')->all())->toBe([2])
        ->and(Ticket::whereIn('urgent', [false])->pluck('id')->all())->toBe([2]);

    Ticket::where('urgent', false)->update(['urgent' => true]);

    expect(Ticket::where('urgent', true)->count())->toBe(2);
});

it('creates documents from a factory', function () {
    Ticket::factory()->count(3)->sequence(['id' => 1], ['id' => 2], ['id' => 3])->create();

    expect(Ticket::where('state', TicketState::Open)->count())->toBe(3)
        ->and(Ticket::find(3)->title)->toBe("it's broken");
});

it('restores a model and a collection that a queued job serialized', function () {
    Ticket::factory()->create(['id' => 1]);
    Ticket::factory()->create(['id' => 2]);

    $one = unserialize(serialize(new TicketJob(Ticket::find(2))))->tickets;
    $all = unserialize(serialize(new TicketJob(Ticket::orderBy('id')->get())))->tickets;

    expect($one->title)->toBe("it's broken")
        ->and($one->exists)->toBeTrue()
        ->and($all->modelKeys())->toBe([1, 2]);
});
