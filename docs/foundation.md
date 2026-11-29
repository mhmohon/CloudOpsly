# Foundation (phase 1)

**Status: built and tested.** This is the layer every later phase uses to run anything on a server.

## Running a script on a server

```php
Task::queue(
    server: $server,
    name: 'Install Nginx',
    script: Script::render('scripts.install-nginx', ['domain' => $domain]),
    onFinish: MarkServerReady::class, // optional, implements App\Tasks\TaskCallback
    timeout: 1800,
);
```

That records a task, plans its steps, and queues `App\Jobs\RunTask`. The job connects, uploads, runs, streams the output into the task about once a second, then deletes the script from the server.

| Piece                             | File                                                                |
| --------------------------------- | ------------------------------------------------------------------- |
| Task model, step tracking, retry  | [app/Models/Task.php](../app/Models/Task.php)                       |
| The job that runs a task          | [app/Jobs/RunTask.php](../app/Jobs/RunTask.php)                     |
| SSH connection and host key check | [app/Ssh/PhpseclibConnector.php](../app/Ssh/PhpseclibConnector.php) |
| Script rendering and escaping     | [app/Scripts/Script.php](../app/Scripts/Script.php)                 |
| Script templates                  | [resources/views/scripts/](../resources/views/scripts/)             |
| Activity pages                    | [resources/js/pages/tasks/](../resources/js/pages/tasks/)           |

## Writing a script template

Templates are Blade files in `resources/views/scripts/` and start with the shared prelude:

```bash
@include('scripts.partials.prelude')

step "Installing Nginx"
apt-get install -y nginx
echo {{ $domain }}
```

- **Every value is shell-escaped automatically.** `{{ $domain }}` and `{!! $domain !!}` both print one safely quoted shell word. Use `Script::raw()` only for text the panel generated itself, never for user input.
- **`step "..."` lines become the checklist.** They must be literal strings, because the panel reads them from the script before it runs to show the pending steps.
- **The prelude sets `set -euo pipefail`.** The first failing command stops the script, and its line number appears in the output.
- **Write scripts to be idempotent.** Retry runs the whole script again from the top.
- **A script can let a retry continue from the step that failed.** Wrap each step's commands as `if step "Installing Nginx"; then ... fi` and render the script with `resumeFrom` set to the step's name. `step` then returns 1 for every step before that one, so their commands are skipped, and the checklist shows them as done in the last run. Only skip a step when what it produced is still valid. The site setup and deploy scripts do this.
- **Progress that a command redraws in place is kept as one line.** Text after a carriage return replaces the line it is on, so `git clone --progress` shows its latest state instead of hundreds of lines.

## Locks

Tasks with the same lock key run one at a time. The default key is the server's (`server:<id>`). Deploys will use a per-site key. A task waiting for a lock stays **Queued** and is retried every five seconds, for up to six hours.

## Failure handling

| What goes wrong                           | Result                                                                                            |
| ----------------------------------------- | ------------------------------------------------------------------------------------------------- |
| Script exits non-zero                     | Task failed. The step that was running is marked failed                                           |
| Host key differs from the stored one      | Task failed before any credentials are sent                                                       |
| Server rejects the key, or is unreachable | Task failed with the reason                                                                       |
| Connection drops mid-run                  | Task failed. Output gathered so far is kept                                                       |
| Queue worker times out or dies            | Task failed by the job's `failed()` handler                                                       |
| Panel machine restarts mid-task           | `panel:reap-tasks` fails it, 10 minutes past its timeout. Runs every 5 minutes from the scheduler |

## Users

Registration is open only until the first user exists. That user is marked verified, since no mail is set up yet. Add more users with:

```
php artisan panel:user
```

## Development commands

| Command                                                    | Does                                                                                                                  |
| ---------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------- |
| `php artisan panel:server:import <name> <ip> --key=<path>` | Registers a server that already trusts a key you hold, without provisioning it. Mostly superseded by the connect form |
| `php artisan panel:diagnose <server-id>`                   | Runs a read-only check (OS, root access, CPU, memory, disk) and prints the task's link                                |

## Tests

`php artisan test` runs without any server, using a fake SSH connection in `tests/Support/FakeSshConnector.php`.

The real SSH path was checked by hand against an Ubuntu 24.04 machine in OrbStack: a successful run, live output during a 9-second run, a failing step, retry from the browser, a changed host key, a rejected key, and an unreachable host. See [local-testing.md](local-testing.md) for the setup.
