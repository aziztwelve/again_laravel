<?php

namespace Tests\Feature\Tasks;

use App\Models\Task;
use App\Models\TaskPriority;
use App\Models\TaskStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Выполненные задачи уходят в конец списка, как это было в InSales.
 */
class TaskListOrderTest extends TestCase
{
    use DatabaseTransactions;

    public function test_completed_tasks_go_to_the_end_of_the_list(): void
    {
        $user = User::factory()->create();
        $status = TaskStatus::create(['name' => 'Тест '.uniqid(), 'slug' => 'test-'.uniqid(), 'color' => '#999999', 'order' => 1]);
        $priority = TaskPriority::create(['name' => 'Тест '.uniqid(), 'slug' => 'test-'.uniqid(), 'color' => '#999999', 'level' => 1]);

        $make = fn (string $title, $createdAt, $completedAt = null) => tap(Task::create([
            'title' => $title,
            'creator_id' => $user->id,
            'status_id' => $status->id,
            'priority_id' => $priority->id,
            'completed_at' => $completedAt,
        ]), fn (Task $task) => $task->forceFill(['created_at' => $createdAt])->save());

        $old = $make('old open', now()->subDays(3));
        $doneNewer = $make('done', now()->subDay(), now());
        $new = $make('new open', now());

        $titles = collect(
            $this->actingAs($user, 'sanctum')->getJson('/api/tasks?per_page=50')->assertOk()->json('tasks')
        )->whereIn('id', [$old->id, $doneNewer->id, $new->id])->pluck('title')->values()->all();

        $this->assertSame(['new open', 'old open', 'done'], $titles);
    }
}
