# Reference app

Thin Laravel 13 + Filament 5 host for the two ODK Link packages. See [README.md](README.md) for setup, panels and the migration publishing caveat. The shared rules and the skill table are in the root [CLAUDE.md](../../CLAUDE.md); this file holds only the rules that apply inside a real Laravel application.

<laravel-boost-guidelines>
=== artisan rules ===

# Artisan

- Run Artisan commands directly from this directory (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.
- The Boost MCP server does not see this app. Inspect its database with `php artisan db:show`, `php artisan db:table <table>` and `php artisan tinker --execute '...'`, and its logs in `storage/logs/`.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

=== laravel/v13 rules ===

# Laravel 13

- This app uses the streamlined Laravel 11+ structure: register middleware, exceptions, and routing in `bootstrap/app.php` and service providers in `bootstrap/providers.php`. There is no `app/Http/Kernel.php` or `app/Console/Kernel.php`, and commands in `app/Console/Commands/` auto-register.

=== pest/core rules ===

# Pest

- This app uses Pest 5. Create tests with `php artisan make:test --pest {name}`, and pass `--unit` for a unit test. Most tests should be feature tests.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Run tests with `php artisan test --compact`, passing a file path or `--filter=testName` for the narrowest set.

=== spatie/laravel-permission rules ===

# Roles and permissions

- This app requires `spatie/laravel-permission`; the packages do not. Activate the `laravel-permission-development` skill for roles, permissions, policies and team scoping here, and do not introduce the dependency into either package.

</laravel-boost-guidelines>
