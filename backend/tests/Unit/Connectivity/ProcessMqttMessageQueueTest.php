<?php

namespace Tests\Unit\Connectivity;

use App\Jobs\ProcessMqttMessageJob;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Machine messages must be applied in arrival order, so they go on a dedicated
 * queue that only the backend container's single worker consumes, never on the
 * `default` queue a scaled-out `queue-worker` also takes jobs from.
 */
class ProcessMqttMessageQueueTest extends TestCase
{
    public function test_machine_messages_are_dispatched_on_the_mqtt_queue(): void
    {
        Queue::fake();

        ProcessMqttMessageJob::dispatch(1, 'hall1/press3/count', '{"count":1}', now()->toIso8601String());

        Queue::assertPushedOn(ProcessMqttMessageJob::QUEUE, ProcessMqttMessageJob::class);
        Queue::assertPushedOn('mqtt', ProcessMqttMessageJob::class);
    }

    public function test_the_standalone_worker_does_not_consume_machine_messages(): void
    {
        $compose = file_get_contents(base_path('../docker-compose.yml'));
        $entrypoint = file_get_contents(base_path('docker-entrypoint.sh'));

        // The backend's embedded worker takes the mqtt queue first...
        $this->assertStringContainsString('queue:work --queue=mqtt,default', $entrypoint);
        // ...and the standalone worker only `default`, so there is one consumer of `mqtt`.
        $this->assertMatchesRegularExpression('/"queue:work", "--queue=default"/', $compose);
        $this->assertDoesNotMatchRegularExpression('/"queue:work"(?![^\]]*--queue=)/', $compose);
    }
}
