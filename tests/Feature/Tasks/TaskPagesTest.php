<?php

use App\Jobs\RunTask;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

it('requires login', function () {
    $task = Task::factory()->create();

    $this->get(route('tasks.index'))->assertRedirect(route('login'));
    $this->get(route('tasks.show', $task))->assertRedirect(route('login'));
    $this->post(route('tasks.retry', $task))->assertRedirect(route('login'));
});

it('lists tasks newest first without exposing scripts', function () {
    $older = Task::factory()->create(['name' => 'Older']);
    $newer = Task::factory()->create(['name' => 'Newer', 'script' => 'echo SECRET_VALUE']);

    $response = $this->actingAs(User::factory()->create())->get(route('tasks.index'));

    $response->assertInertia(fn (Assert $page) => $page
        ->component('tasks/index')
        ->has('tasks.data', 2)
        ->where('tasks.data.0.id', $newer->id)
        ->where('tasks.data.1.id', $older->id)
        ->missing('tasks.data.0.script'));
    expect($response->getContent())->not->toContain('SECRET_VALUE');
});

it('shows a task with its steps and output', function () {
    $task = Task::factory()->failed()->create();

    $this->actingAs(User::factory()->create())
        ->get(route('tasks.show', $task))
        ->assertInertia(fn (Assert $page) => $page
            ->component('tasks/show')
            ->where('task.id', $task->id)
            ->where('task.status', 'failed')
            ->where('task.steps.0.status', 'failed')
            ->where('task.output', "::step:: Checking\nboom\n")
            ->where('task.error', 'The script exited with status 1.')
            ->missing('task.script'));
});

it('retries a failed task and opens the new one', function () {
    Queue::fake();
    $user = User::factory()->create();
    $task = Task::factory()->failed()->create();

    $response = $this->actingAs($user)->post(route('tasks.retry', $task));

    $retry = Task::latest('id')->first();
    $response->assertRedirect(route('tasks.show', $retry));
    expect($retry->retry_of_id)->toBe($task->id)
        ->and($retry->user_id)->toBe($user->id);
    Queue::assertPushed(RunTask::class);
});

it('only retries failed tasks', function () {
    $task = Task::factory()->create();

    $this->actingAs(User::factory()->create())
        ->post(route('tasks.retry', $task))
        ->assertStatus(409);
});
