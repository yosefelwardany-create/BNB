<?php

declare(strict_types=1);

namespace App\Domain\Home\Services;

use App\Domain\Home\Contracts\HomeTool;
use App\Domain\Home\Contracts\ReadTool;
use App\Domain\Home\Contracts\WriteTool;
use App\Domain\Home\Data\HomeAnswer;
use App\Domain\Home\Data\HomeContext;
use App\Domain\Home\Data\ToolCall;
use App\Domain\Home\Tools\Read;
use App\Domain\Home\Tools\Write;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Everything the conversation can do. Whatever picks a tool, a rule, a button
 * or a model, comes through here: the permission is checked and the arguments
 * are validated each time, and a tool that is not on this list does not exist.
 */
class HomeTools
{
    /** @var list<class-string<HomeTool>> */
    private const TOOLS = [
        Read\TodayTool::class,
        Read\GuestsWaitingTool::class,
        Read\GuestMessagesTool::class,
        Read\StaysTool::class,
        Read\WhyUncheckedTool::class,
        Read\ApprovalsTool::class,
        Read\PerformanceTool::class,
        Read\ShowSettingTool::class,
        Read\FindBookingTool::class,
        Read\AvailabilityTool::class,
        Read\TasksTool::class,
        Read\ReviewsTool::class,
        Read\BalancesTool::class,
        Read\PricingTool::class,
        Read\ReportTool::class,
        Read\ActivityTool::class,
        Read\ConnectionsTool::class,
        Read\NextStepTool::class,
        Read\HelpTool::class,
        Write\AgentSettingTool::class,
        Write\PauseRepliesTool::class,
        Write\ResumeRepliesTool::class,
        Write\MarkHandledTool::class,
        Write\SendGuestMessageTool::class,
        Write\AddNoteTool::class,
        Write\ApprovePhotoCheckTool::class,
        Write\DecideChangeRequestTool::class,
        Write\DecideAgentActionTool::class,
        Write\DecideLearningTool::class,
        Write\CreateTaskTool::class,
        Write\BlockDatesTool::class,
        Write\UnblockDatesTool::class,
    ];

    /** @var array<string, HomeTool> */
    private array $made = [];

    public function __construct(private readonly Container $container) {}

    public function find(string $key): ?HomeTool
    {
        foreach (self::TOOLS as $class) {
            if ($class::key() === $key) {
                return $this->made[$key] ??= $this->container->make($class);
            }
        }

        return null;
    }

    /** @return list<HomeTool> The ones this person's permissions reach. */
    public function available(HomeContext $context): array
    {
        return array_values(array_filter(
            array_map(fn (string $class): HomeTool => $this->find($class::key()), self::TOOLS),
            fn (HomeTool $tool): bool => $this->allowed($tool, $context),
        ));
    }

    public function allowed(HomeTool $tool, HomeContext $context): bool
    {
        foreach ($tool->permissions() as $permission) {
            if (! $context->can($permission)) {
                return false;
            }
        }

        return true;
    }

    /** @throws ValidationException */
    public function read(ToolCall $call, HomeContext $context): HomeAnswer
    {
        $tool = $this->find($call->tool);

        if (! $tool instanceof ReadTool) {
            throw ValidationException::withMessages(['tool' => 'That is not something Home can look up.']);
        }

        if (! $this->allowed($tool, $context)) {
            return new HomeAnswer('You do not have access to that. ('.$tool->describe().'.)');
        }

        [$answer, $leaned] = $context->noting(fn (): HomeAnswer => $tool->read($context, $this->arguments($tool, $call->arguments)));
        $answer->requires = array_values(array_unique([...$answer->requires, ...$tool->permissions(), ...$leaned]));

        return $answer;
    }

    /** @throws ValidationException */
    public function write(string $key): WriteTool
    {
        $tool = $this->find($key);

        if (! $tool instanceof WriteTool) {
            throw ValidationException::withMessages(['tool' => 'That is not something Home can change.']);
        }

        return $tool;
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function arguments(HomeTool $tool, array $given): array
    {
        $rules = $tool->arguments();

        if (array_diff(array_keys($given), array_map(static fn (string $key): string => explode('.', $key)[0], array_keys($rules))) !== []) {
            throw ValidationException::withMessages(['arguments' => 'That was asked in a way Home does not know.']);
        }

        return Validator::make($given, $rules)->validate();
    }
}
