<?php

namespace Tests\Feature\Tasks;

use App\Models\Task;
use App\Models\TaskLabel;
use App\Models\TaskPriority;
use App\Models\TaskStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Правка задачи из карточки заказа и из раздела «Задачи».
 */
class TaskUpdateTest extends TestCase
{
    use DatabaseTransactions;

    private function taskStatus(string $name): TaskStatus
    {
        return TaskStatus::firstOrCreate(
            ['name' => $name],
            ['slug' => Str::slug($name).'-'.uniqid(), 'color' => '#999999', 'order' => 1],
        );
    }

    private function task(array $attributes = []): Task
    {
        $priority = TaskPriority::create(['name' => 'Тест '.uniqid(), 'slug' => 'test-'.uniqid(), 'color' => '#999999', 'level' => 1]);
        $user = User::factory()->create();
        $this->actingAs($user, 'sanctum');

        return Task::create(array_merge([
            'title' => 'отгрузить',
            'creator_id' => $user->id,
            'status_id' => $this->taskStatus('Тест открыта')->id,
            'priority_id' => $priority->id,
        ], $attributes));
    }

    public function test_form_fields_are_saved(): void
    {
        $task = $this->task();
        $assignee = User::factory()->create();
        $label = TaskLabel::create(['name' => 'Тест '.uniqid(), 'slug' => 'test-'.uniqid(), 'color' => '#999999']);

        $this->putJson("/api/tasks/{$task->id}", [
            'title' => 'отгрузить завтра',
            'description' => 'позвонить клиенту',
            'status_id' => $task->status_id,
            'priority_id' => $task->priority_id,
            'assignee_id' => $assignee->id,
            'due_date' => '2026-12-23T00:00:00.000Z', // так дату отправляет форма
            'started_at' => null,
            'estimated_time' => '15',
            'spent_time' => 0,
            'labels' => [$label->id],
        ])->assertOk();

        $task->refresh();
        $this->assertSame('отгрузить завтра', $task->title);
        $this->assertSame('позвонить клиенту', $task->description);
        $this->assertSame($assignee->id, $task->assignee_id);
        $this->assertSame('2026-12-23 00:00:00', $task->due_date->format('Y-m-d H:i:s'));
        $this->assertSame([$label->id], $task->labels->pluck('id')->all());
        $this->assertNull($task->completed_at);
    }

    public function test_completed_status_marks_the_task_done_and_another_status_reopens_it(): void
    {
        $task = $this->task();
        $open = $task->status_id;

        $this->putJson("/api/tasks/{$task->id}", ['status_id' => $this->taskStatus('Завершено')->id])->assertOk();
        $this->assertNotNull($task->refresh()->completed_at);

        $this->putJson("/api/tasks/{$task->id}", ['status_id' => $open])->assertOk();
        $this->assertNull($task->refresh()->completed_at);
    }

    public function test_editing_a_completed_task_keeps_its_completion_time(): void
    {
        $task = $this->task(['status_id' => $this->taskStatus('Завершено')->id, 'completed_at' => '2026-12-20 12:30:00']);

        $this->putJson("/api/tasks/{$task->id}", ['title' => 'новый текст', 'status_id' => $task->status_id])->assertOk();

        $this->assertSame('2026-12-20 12:30:00', $task->refresh()->completed_at->format('Y-m-d H:i:s'));
    }
}
