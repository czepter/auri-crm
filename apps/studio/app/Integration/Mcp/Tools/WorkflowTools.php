<?php

namespace App\Integration\Mcp\Tools;

use App\Integration\Mcp\ToolDefinition;
use Illuminate\Contracts\JsonSchema\JsonSchema;

/**
 * AURIC-167: workflows as the editor sees them. Automatic mode, resuming a
 * paused workflow and lifting the global pause have no tool: the api surface
 * refuses them to every token.
 */
final class WorkflowTools
{
    private const READ = ['readOnlyHint' => true, 'openWorldHint' => false];

    /** @return list<ToolDefinition> */
    public static function definitions(): array
    {
        return [
            new ToolDefinition(
                name: 'list_workflows',
                title: 'List workflows',
                description: 'Every workflow of the studio with its mode, published and draft version, and whether all workflows are paused.',
                method: 'GET',
                path: '/workflows',
                schema: fn (JsonSchema $schema) => [],
                annotations: self::READ,
            ),

            new ToolDefinition(
                name: 'get_workflow',
                title: 'Get a workflow',
                description: 'The published graph, the draft graph with its errors, and the draft revision save_workflow_draft expects.',
                method: 'GET',
                path: '/workflows/{workflow}',
                schema: fn (JsonSchema $schema) => [
                    'workflow' => $schema->string()->description('The workflow public id')->required(),
                ],
                annotations: self::READ,
            ),

            new ToolDefinition(
                name: 'get_workflow_schema',
                title: 'Get the workflow graph schema',
                description: 'The JSON Schema of a workflow graph (triggers, actions, waits, branch conditions), the placeholders each action may use in its texts, and the modes.',
                method: 'GET',
                path: '/workflows/schema',
                schema: fn (JsonSchema $schema) => [],
                annotations: self::READ,
            ),

            new ToolDefinition(
                name: 'create_workflow',
                title: 'Create a workflow',
                description: 'A new workflow, switched off. A graph sent along becomes its draft, valid or not.',
                method: 'POST',
                path: '/workflows',
                schema: fn (JsonSchema $schema) => [
                    'name' => $schema->string()->required(),
                    'key' => $schema->string()->description('Unique per studio, letters, digits, - and _. Derived from the name when left out.'),
                    'graph' => $schema->object()->description('A graph as get_workflow_schema describes it.'),
                ],
            ),

            new ToolDefinition(
                name: 'duplicate_workflow',
                title: 'Duplicate a workflow',
                description: 'A switched-off copy whose draft is the original\'s draft, or its published graph when there is no draft.',
                method: 'POST',
                path: '/workflows/{workflow}/duplicate',
                schema: fn (JsonSchema $schema) => [
                    'workflow' => $schema->string()->description('The workflow public id')->required(),
                    'name' => $schema->string()->description('Defaults to the original name with "(Kopie)".'),
                ],
            ),

            new ToolDefinition(
                name: 'save_workflow_draft',
                title: 'Save a workflow draft',
                description: 'Replaces the whole draft graph. An invalid graph is saved and its errors come back with node ids. Refused with 409 when the draft changed since expected_revision was read.',
                method: 'PUT',
                path: '/workflows/{workflow}/draft',
                schema: fn (JsonSchema $schema) => [
                    'workflow' => $schema->string()->description('The workflow public id')->required(),
                    'graph' => $schema->object()->description('The complete graph.')->required(),
                    'expected_revision' => $schema->string()->description('draft.revision from get_workflow. Leave out when the workflow has no draft.'),
                ],
                annotations: ToolDefinition::OVERWRITES,
                payload: fn (array $arguments) => [
                    'graph' => $arguments['graph'],
                    'expected_revision' => $arguments['expected_revision'] ?? null,
                ],
            ),

            new ToolDefinition(
                name: 'validate_workflow',
                title: 'Validate a workflow',
                description: 'Checks a graph sent along, or the saved draft, the way publishing does: errors with node id, code and message.',
                method: 'POST',
                path: '/workflows/{workflow}/validate',
                schema: fn (JsonSchema $schema) => [
                    'workflow' => $schema->string()->description('The workflow public id')->required(),
                    'graph' => $schema->object()->description('Checks this graph instead of the saved draft.'),
                ],
                annotations: self::READ,
            ),

            new ToolDefinition(
                name: 'publish_workflow',
                title: 'Publish a workflow',
                description: 'Freezes the draft as the next version. Runs already started stay on their version. Refused while the draft has errors or the workflow is automatic.',
                method: 'POST',
                path: '/workflows/{workflow}/publish',
                schema: fn (JsonSchema $schema) => [
                    'workflow' => $schema->string()->description('The workflow public id')->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
            ),

            new ToolDefinition(
                name: 'set_workflow_mode',
                title: 'Set a workflow\'s mode',
                description: 'draft prepares messages for the studio to send and needs a published version; off stops it and its open runs for good. Automatic mode is the owner\'s, in the app.',
                method: 'PATCH',
                path: '/workflows/{workflow}/mode',
                schema: fn (JsonSchema $schema) => [
                    'workflow' => $schema->string()->description('The workflow public id')->required(),
                    'mode' => $schema->string()->enum(['draft', 'off'])->required(),
                ],
                annotations: ToolDefinition::OVERWRITES,
            ),

            new ToolDefinition(
                name: 'pause_all_workflows',
                title: 'Pause all workflows',
                description: 'Stops every workflow of the studio at once. Only the owner lifts the pause, in the app.',
                method: 'PATCH',
                path: '/workflows/pause',
                schema: fn (JsonSchema $schema) => [],
                annotations: ToolDefinition::OVERWRITES,
                payload: fn (array $arguments) => ['paused' => true],
            ),

            new ToolDefinition(
                name: 'simulate_workflow',
                title: 'Simulate a workflow',
                description: 'Plays the draft (or a graph sent along) through for one case without waiting and without sending anything: each step with its simulated time and what it would do.',
                method: 'POST',
                path: '/workflows/{workflow}/simulate',
                schema: fn (JsonSchema $schema) => [
                    'workflow' => $schema->string()->description('The workflow public id')->required(),
                    'case' => $schema->string()->description('The case public id')->required(),
                    'graph' => $schema->object()->description('Simulates this graph instead of the draft.'),
                    'mode' => $schema->string()->enum(['draft', 'automatic'])->description('Defaults to draft.'),
                    'events' => $schema->array()->items($schema->object([
                        'at' => $schema->string()->description('ISO 8601')->required(),
                        'event' => $schema->string()->description('A wait event from get_workflow_schema, or customer_replied')->required(),
                    ]))->description('What happens to the case meanwhile.'),
                ],
                annotations: self::READ,
            ),

            new ToolDefinition(
                name: 'list_workflow_runs',
                title: 'List a workflow\'s runs',
                description: 'The latest 100 runs of one workflow, with case, pinned version and status.',
                method: 'GET',
                path: '/workflows/{workflow}/runs',
                schema: fn (JsonSchema $schema) => [
                    'workflow' => $schema->string()->description('The workflow public id')->required(),
                ],
                annotations: self::READ,
            ),

            new ToolDefinition(
                name: 'list_case_workflow_runs',
                title: 'List a case\'s workflow runs',
                description: 'The latest 100 workflow runs on one case.',
                method: 'GET',
                path: '/cases/{case}/workflow-runs',
                schema: fn (JsonSchema $schema) => [
                    'case' => $schema->string()->description('The case public id')->required(),
                ],
                annotations: self::READ,
            ),

            new ToolDefinition(
                name: 'get_run_log',
                title: 'Get a workflow run\'s log',
                description: 'One run with every step it took: time, result, reason, channel and version.',
                method: 'GET',
                path: '/workflow-runs/{run}',
                schema: fn (JsonSchema $schema) => [
                    'run' => $schema->string()->description('The run public id')->required(),
                ],
                annotations: self::READ,
            ),
        ];
    }
}
