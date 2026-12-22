<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Illuminate\Support\Collection;
use Stats4sd\OdkLink\Core\Contracts\AdministratorResolver;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\Support\OperationNotification;

/** The host notifier and administrator list of the package suite: records every delivery. */
class CapturingNotifier implements AdministratorResolver, OperationNotifier
{
    /** @var list<array{0: OperationNotification, 1: Collection}> */
    public array $deliveries = [];

    /** @param  Collection<int, mixed>  $administrators */
    public function __construct(public Collection $administrators) {}

    /** Binds a fresh notifier, which also answers as the administrator resolver. */
    public static function install(mixed ...$administrators): self
    {
        $notifier = new self(collect($administrators));

        app()->instance(OperationNotifier::class, $notifier);
        app()->instance(AdministratorResolver::class, $notifier);

        return $notifier;
    }

    public function send(OperationNotification $notification, Collection $recipients): void
    {
        $this->deliveries[] = [$notification, $recipients];
    }

    public function administrators(): Collection
    {
        return $this->administrators;
    }
}
