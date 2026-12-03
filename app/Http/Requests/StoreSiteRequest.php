<?php

namespace App\Http\Requests;

use App\Enums\DatabaseEngine;
use App\Enums\ServerStatus;
use App\Enums\SiteType;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Sites\DeployKey;
use App\Sites\SiteNaming;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSiteRequest extends FormRequest
{
    public const BRANCH_PATTERN = '/^(?!-)(?!.*\.\.)[A-Za-z0-9._\/-]{1,200}$/';

    public const REPOSITORY_PATTERN = '/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/';

    protected function prepareForValidation(): void
    {
        $aliases = $this->input('aliases', []);

        if (is_string($aliases)) {
            $aliases = preg_split('/[\s,]+/', $aliases, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $domain = strtolower(trim((string) $this->input('domain')));

        // A test domain is made by the panel from a short name and the server's IP.
        if ($this->input('domain_mode') === 'test') {
            $server = $this->targetServer();
            $label = trim((string) $this->input('test_label')) ?: basename((string) $this->input('repository'))
                ?: (string) data_get($this->input('wordpress'), 'title') ?: 'site';
            $domain = $server !== null ? (SiteNaming::testDomain($label, $server) ?? '') : '';
        }

        $this->merge([
            'domain' => $domain,
            'aliases' => array_values(array_unique(array_map(fn ($a) => strtolower(trim((string) $a)), (array) $aliases))),
            'repository' => $this->input('repository') ?: null,
            'database' => $this->input('database') ?: null,
            'web_directory' => trim((string) $this->input('web_directory'), '/'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $type = SiteType::tryFrom((string) $this->input('type'));
        $server = $this->targetServer();

        return [
            'server_id' => ['required', 'integer', Rule::exists('servers', 'id')->where('status', ServerStatus::Active->value)->where('workspace_id', Workspace::requireCurrentId())],
            'type' => ['required', Rule::enum(SiteType::class)],
            'domain_mode' => ['nullable', 'in:live,test'],
            'test_label' => ['nullable', 'string', 'max:40'],
            'domain' => ['required', 'string', 'regex:'.SiteNaming::DOMAIN_PATTERN, Rule::unique('sites', 'domain')],
            'aliases' => ['array', 'max:10'],
            'aliases.*' => ['string', 'distinct', 'regex:'.SiteNaming::DOMAIN_PATTERN, 'different:domain', Rule::unique('sites', 'domain')],
            'repository' => [Rule::requiredIf($type !== SiteType::WordPress), 'nullable', 'string', 'regex:'.self::REPOSITORY_PATTERN],
            'installation_id' => ['nullable', 'integer', Rule::exists('github_installations', 'id')->where('workspace_id', Workspace::requireCurrentId())],
            // A key made on this form for a private repository, used instead of the GitHub App.
            'deploy_key_id' => ['nullable', 'uuid', 'prohibits:installation_id'],
            'branch' => [Rule::requiredIf($this->input('repository') !== null), 'nullable', 'string', 'regex:'.self::BRANCH_PATTERN],
            'php_version' => [
                Rule::requiredIf($type?->usesPhp() ?? false), 'nullable', 'string',
                Rule::in($server?->phpVersions() ?? []),
            ],
            'node_version' => ['nullable', 'string', Rule::in($server?->nodeVersions() ?? [])],
            'web_directory' => ['nullable', 'string', 'max:100', 'regex:/^(?!.*\.\.)[A-Za-z0-9._\/-]*$/'],
            'deploy_script' => ['nullable', 'string', 'max:10000'],
            'auto_deploy' => ['boolean'],
            'spa_fallback' => ['boolean'],
            'database' => ['nullable', Rule::enum(DatabaseEngine::class)],
            'redis' => ['boolean'],
            'wordpress_target' => ['nullable', 'string', 'regex:/^(theme|plugin):[A-Za-z0-9_.-]+$/'],
            'wordpress.title' => [Rule::requiredIf($type === SiteType::WordPress), 'nullable', 'string', 'max:100'],
            'wordpress.user' => [Rule::requiredIf($type === SiteType::WordPress), 'nullable', 'string', 'regex:/^[A-Za-z0-9_.@-]{3,60}$/', 'not_in:admin,administrator'],
            'wordpress.email' => [Rule::requiredIf($type === SiteType::WordPress), 'nullable', 'email', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'domain.required' => $this->input('domain_mode') === 'test'
                ? 'A test domain needs a server with an IPv4 address. Enter a live domain instead.'
                : 'Enter the domain the site will use.',
            'domain.regex' => 'Enter a lower-case domain such as shop.example.com, without http://.',
            'domain.unique' => 'Another site already uses this domain.',
            'aliases.*.regex' => 'Each alias must be a domain such as www.example.com.',
            'php_version.in' => 'That PHP version is not installed on the chosen server.',
            'node_version.in' => 'That Node.js version is not installed on the chosen server.',
            'branch.regex' => 'That is not a valid branch name.',
            'web_directory.regex' => 'Use a folder inside the repository, such as public or dist.',
            'wordpress.user.not_in' => 'Pick a less guessable admin username.',
            'server_id.exists' => 'Choose a server that has finished setting up.',
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $server = $this->targetServer();
                $engine = DatabaseEngine::tryFrom((string) $this->input('database'));
                $type = SiteType::tryFrom((string) $this->input('type'));

                if ($type === SiteType::WordPress) {
                    $engine = DatabaseEngine::MySql;
                }

                if ($server !== null && $engine !== null && ! $server->hasSoftware($engine->value)) {
                    $validator->errors()->add($type === SiteType::WordPress ? 'type' : 'database', "{$engine->label()} is not installed on {$server->name}.");
                }

                if ($server !== null && $this->boolean('redis') && $type?->supportsRedis() && ! $server->hasSoftware('redis')) {
                    $validator->errors()->add('redis', "Redis is not installed on {$server->name}.");
                }

                if ($server !== null && $type === SiteType::Node && $server->nodeVersions() === []) {
                    $validator->errors()->add('type', "Node.js is not installed on {$server->name}.");
                }

                if ($this->filled('deploy_key_id') && $this->deployKey() === null) {
                    $validator->errors()->add('repository', 'The deploy key has expired. Make a new one, add it on GitHub, and try again.');
                }

                if (Site::query()->whereJsonContains('aliases', $this->input('domain'))->exists()) {
                    $validator->errors()->add('domain', 'Another site already uses this domain as an alias.');
                }
            },
        ];
    }

    /**
     * The deploy key this person made on the form for the chosen repository, if any.
     *
     * @return array{private: string, public: string}|null
     */
    public function deployKey(): ?array
    {
        /** @var User $user */
        $user = $this->user();

        return $this->filled('deploy_key_id') && is_string($this->input('repository'))
            ? DeployKey::pending((string) $this->input('deploy_key_id'), $user, $this->input('repository'))
            : null;
    }

    public function targetServer(): ?Server
    {
        return Server::query()->whereKey($this->integer('server_id'))->first();
    }
}
