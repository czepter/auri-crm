<?php

namespace App\Automation\Actions;

use App\Automation\Models\WorkflowDefinition;
use App\Automation\Support\WorkflowTemplates;
use Illuminate\Support\Facades\DB;

/** Replaces the draft with the current standard; publishing it stays a step of its own. */
class ResetWorkflowToTemplate
{
    public function __construct(
        private readonly WorkflowTemplates $templates,
        private readonly SaveWorkflowDraft $save,
    ) {}

    public function __invoke(WorkflowDefinition $definition): void
    {
        $template = $this->templates->find((string) $definition->source_template_key);

        abort_if($template === null, 404);

        DB::transaction(function () use ($definition, $template) {
            $draft = ($this->save)($definition, $this->templates->graph($template));
            $draft->update(['source_template_version' => $template['version']]);
            $definition->update(['source_template_version' => $template['version']]);
        });
    }
}
