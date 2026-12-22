<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Illuminate\Support\Facades\Log;
use LogicException;
use Stats4sd\OdkLink\Core\Exceptions\BuildRefused;
use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\DefinitionProblem;
use Stats4sd\OdkLink\Core\Forms\FormResolver;
use Stats4sd\OdkLink\Core\Forms\FormValidation;
use Stats4sd\OdkLink\Core\Forms\FormValidator;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Forms\References;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\TemplateLock;

/**
 * Records what a form is now as a build: the one place an `odk_form_builds` row is made.
 *
 * It resolves the form, makes the owner's missing data structures, validates, and then either finds the
 * build that already has these inputs or inserts a new one. Only the draft build, the pending build (the
 * newest, when it was never deployed) and the published build are ever found again: an older version cannot
 * be published a second time on ODK Central.
 *
 * It authorises nothing, reads no file and makes no request: the job that calls it does the rest. It must be
 * called inside a transaction (`Operations::write()`), which a refusal rolls back whole, and before that
 * transaction has read anything without a lock: see the note on the locks below.
 */
class FormBuilder
{
    public function __construct(
        private TemplateLock $lock,
        private FormResolver $resolver,
        private FormValidator $validator,
        private OwnerDataStructures $structures,
        private AttachmentCollector $attachments,
        private BuildVersion $version,
        private MarkFormsStale $stale,
    ) {}

    /**
     * @throws BuildRefused `form_invalid` when validation has a blocking problem; nothing is written
     * @throws LogicException outside a transaction
     */
    public function snapshot(Form $form, ?int $requestedBy): BuildSnapshot
    {
        if ($form->getConnection()->transactionLevel() === 0) {
            throw new LogicException('A form is built only inside a database transaction.');
        }

        // The template first, then the form: the order every change to an owner's content takes them in.
        // Both are locking reads and nothing is read before them, so the transaction's view of the database
        // begins once the locks are held: a change that committed while this waited is in the build, and
        // its mark is the one consumed below.
        $template = Template::query()->whereKey($form->template_id)->sharedLock()->firstOrFail();
        $this->lock->shared($template);
        $form = Form::query()->whereKey($form->getKey())->lockForUpdate()->firstOrFail();

        $definition = $this->resolver->resolve($form);

        if ($this->structures->ensure($form, $definition)) {
            $definition = $this->resolver->resolve($form);
        }

        $definition = $this->structures->withCommittedVariables($form, $definition);

        [$attachments, $attachmentProblems] = $this->attachments->collect($definition);
        $validation = new FormValidation($definition, [...$this->validator->validate($definition)->problems, ...$attachmentProblems]);

        if (! $validation->passes()) {
            throw BuildRefused::invalid($validation);
        }

        if ($definition->templateRevisionId === null) {
            throw new LogicException('A form of a template that was never imported cannot be built.');
        }

        $inputs = BuildInputs::of($definition, $attachments, array_values(array_filter($validation->codes(), fn (string $code): bool => ! ProblemCode::from($code)->isBlocking())));

        $build = $this->existingBuild($form, $inputs);
        $reused = $build !== null;
        $build ??= $this->insert($form, $definition, $inputs, $requestedBy);

        return new BuildSnapshot(
            build: $build,
            reused: $reused,
            inputs: $inputs,
            validation: $validation,
            consumedStale: $this->stale->consume($form),
            warnings: $this->warnings($form, $template, $validation),
        );
    }

    /** The draft build, the pending build or the published build, in that order, when it has these hashes. */
    private function existingBuild(Form $form, BuildInputs $inputs): ?FormBuild
    {
        $newest = FormBuild::query()->withoutPayload()->where('form_id', $form->getKey())->orderByDesc('number')->first();

        if ($newest === null) {
            return null;
        }

        $pointed = FormBuild::query()
            ->withoutPayload()
            ->whereKey(array_values(array_filter([$form->draft_build_id, $form->published_build_id])))
            ->get()
            ->keyBy('id');

        $candidates = [
            $pointed->get($form->draft_build_id),
            $newest->deployed_at === null ? $newest : null,
            $pointed->get($form->published_build_id),
        ];

        foreach ($candidates as $candidate) {
            if ($candidate !== null && $candidate->input_hash === $inputs->inputHash && $candidate->mapping_hash === $inputs->mappingHash) {
                return FormBuild::query()->findOrFail($candidate->getKey());
            }
        }

        return null;
    }

    /** The number is the form's highest plus one, which the lock on the form row makes safe. */
    private function insert(Form $form, FormDefinition $definition, BuildInputs $inputs, ?int $requestedBy): FormBuild
    {
        $number = (int) FormBuild::query()->where('form_id', $form->getKey())->max('number') + 1;

        $build = new FormBuild([
            'form_id' => $form->getKey(),
            'number' => $number,
            'central_version' => $this->version->next($number),
            'template_revision_id' => $definition->templateRevisionId,
            'requested_by' => $requestedBy,
            'input_hash' => $inputs->inputHash,
            'mapping_hash' => $inputs->mappingHash,
            'manifest' => $inputs->manifest,
            'mapping' => $inputs->mapping,
        ]);
        $build->save();

        return $build->refresh();
    }

    /**
     * The warnings of the validation as the operation keeps them. The two a person cannot see in the form
     * itself are logged once each: the default language that had to be replaced, and the instance name
     * that was left out, with the questions it names and the form lacks.
     *
     * @return list<array{code: string, params: array<string, scalar|list<scalar>>}>
     */
    private function warnings(Form $form, Template $template, FormValidation $validation): array
    {
        return array_map(function (DefinitionProblem $problem) use ($form, $template, $validation): array {
            $params = $problem->params;

            if ($problem->code === ProblemCode::InstanceNameDropped) {
                $instanceName = $template->settings['instance_name'] ?? null;
                $params['questions'] = array_values(array_diff(References::in(is_string($instanceName) ? $instanceName : null), $validation->definition->questionNames()));
            }

            if (in_array($problem->code, [ProblemCode::InstanceNameDropped, ProblemCode::DefaultLanguageUnavailable], true)) {
                Log::warning('ODK Link built a form with a setting it could not keep.', ['form_id' => $form->getKey(), 'code' => $problem->code->value, ...$params]);
            }

            return ['code' => $problem->code->value, 'params' => $params];
        }, $validation->warnings());
    }
}
