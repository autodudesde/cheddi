<?php

declare(strict_types=1);

namespace AutoDudes\Cheddi\Onboarding;

use AutoDudes\AiSuite\Events\CollectOnboardingStepsEvent;
use AutoDudes\AiSuite\Onboarding\AbstractSettingsStep;
use AutoDudes\AiSuite\Onboarding\ExtensionSettingsWriter;
use AutoDudes\AiSuite\Onboarding\OnboardingGroupService;
use AutoDudes\AiSuite\Onboarding\OnboardingNote;
use AutoDudes\AiSuite\Onboarding\OnboardingOption;
use AutoDudes\AiSuite\Onboarding\OnboardingQuestion;
use AutoDudes\AiSuite\Onboarding\OnboardingValidationException;
use AutoDudes\AiSuite\Onboarding\Step\EditorGroupStep;
use AutoDudes\AiSuite\Utility\ByomIdentifierUtility;
use AutoDudes\Cheddi\Enumeration\CheddiPermissionEnumeration;
use AutoDudes\Cheddi\Service\Chat\GdprModelPolicy;

class CheddiOnboardingStep extends AbstractSettingsStep
{
    private const LL = 'LLL:EXT:cheddi/Resources/Private/Language/locallang_mod.xlf:cheddi.onboarding.';
    private const FULL = 'full';
    private const INHERIT = 'inherit';
    private const EU = 'eu';
    private const ALL = 'all';
    private const WORKSPACE = 'workspace';
    private const LIVE = 'live';
    private const CUSTOM = 'custom';
    private const ENABLED = ['enabled' => '1'];
    private const CUSTOM_ONLY = ['enabled' => '1', 'preset' => self::CUSTOM];
    private const NOT_PRESELECTED = [CheddiPermissionEnumeration::MEDIA_UPLOAD, CheddiPermissionEnumeration::RENDERED_PAGE_READ];

    public function __construct(
        ExtensionSettingsWriter $settingsWriter,
        protected readonly OnboardingGroupService $groupService,
        protected readonly GdprModelPolicy $gdprModelPolicy,
    ) {
        parent::__construct($settingsWriter);
    }

    public function __invoke(CollectOnboardingStepsEvent $event): void
    {
        $event->addStep($this);
    }

    public function getIdentifier(): string
    {
        return 'cheddi';
    }

    public function getLabel(): string
    {
        return self::LL.'label';
    }

    public function getTitle(): string
    {
        return self::LL.'title';
    }

    public function getDescription(): string
    {
        return self::LL.'description';
    }

    public function getSorting(): int
    {
        return 60;
    }

    public function isRequired(): bool
    {
        return false;
    }

    public function isComplete(): bool
    {
        return \in_array(CheddiPermissionEnumeration::INTERFACE, $this->groupService->find()['permissions'] ?? [], true);
    }

    public function getQuestions(): array
    {
        return [
            new OnboardingQuestion('enabled', OnboardingQuestion::TYPE_TOGGLE, self::LL.'question.enabled', self::LL.'question.enabled.description'),
            new OnboardingQuestion('region', OnboardingQuestion::TYPE_CHOICE, self::LL.'question.region', '', [
                new OnboardingOption(self::EU, self::LL.'option.eu', self::LL.'option.eu.description', icon: 'actions-lock'),
                new OnboardingOption(self::ALL, self::LL.'option.all', self::LL.($this->aiSuiteIsEuOnly() ? 'option.all.locked' : 'option.all.description'), icon: 'actions-globe', disabled: $this->aiSuiteIsEuOnly()),
            ], visibleWhen: self::ENABLED),
            new OnboardingQuestion('writeMode', OnboardingQuestion::TYPE_CHOICE, self::LL.'question.writeMode', '', [
                new OnboardingOption(self::WORKSPACE, self::LL.'option.workspace', self::LL.'option.workspace.description', true, 'actions-document-open'),
                new OnboardingOption(self::LIVE, self::LL.'option.live', self::LL.'option.live.description', icon: 'actions-document-save'),
            ], visibleWhen: self::ENABLED),
            new OnboardingQuestion('preset', OnboardingQuestion::TYPE_CHOICE, self::LL.'question.preset', '', [
                new OnboardingOption(self::FULL, self::LL.'preset.full', self::LL.'preset.full.description', icon: 'actions-star'),
                new OnboardingOption(self::CUSTOM, self::LL.'preset.custom', self::LL.'preset.custom.description', icon: 'actions-cog'),
            ], visibleWhen: self::ENABLED),
            new OnboardingQuestion('features', OnboardingQuestion::TYPE_CHECKLIST, self::LL.'question.features', self::LL.'question.features.description', $this->featureOptions(), advanced: true, section: self::LL.'section.custom', visibleWhen: self::CUSTOM_ONLY),
            new OnboardingQuestion('models', OnboardingQuestion::TYPE_CHECKLIST, self::LL.'question.models', self::LL.($this->isEuOnly() ? 'question.models.eu' : 'question.models.description'), $this->modelOptions(), advanced: true, section: self::LL.'section.custom', visibleWhen: self::CUSTOM_ONLY),
        ];
    }

    public function getAnswers(): array
    {
        $answers = [
            'region' => $this->isEuOnly() ? self::EU : self::ALL,
            'writeMode' => $this->effectiveWriteMode(),
        ];
        $permissions = $this->groupService->find()['permissions'] ?? [];
        $enabled = \in_array(CheddiPermissionEnumeration::INTERFACE, $permissions, true);
        $features = $enabled
            ? array_values(array_diff(EditorGroupStep::selected($permissions, CheddiPermissionEnumeration::FEATURES), [CheddiPermissionEnumeration::INTERFACE]))
            : array_values(array_diff($this->allFeatures(), self::NOT_PRESELECTED));
        $models = $enabled ? EditorGroupStep::selected($permissions, CheddiPermissionEnumeration::MODELS) : $this->allowedModels();

        return $answers + [
            'enabled' => $enabled ? '1' : '0',
            'preset' => [] === array_diff($this->allFeatures(), $features) && [] === array_diff($this->allowedModels(), $models) ? self::FULL : self::CUSTOM,
            'features' => $features,
            'models' => $models,
        ];
    }

    public function getNotes(): array
    {
        return null === $this->groupService->find() ? [new OnboardingNote(self::LL.'note.groupMissing', OnboardingNote::WARNING)] : [];
    }

    public function getSummary(): array
    {
        $group = $this->groupService->find();

        return null !== $group && $this->isComplete()
            ? [new OnboardingNote(self::LL.'summary.on', OnboardingNote::SUCCESS, [$group['title']])]
            : [new OnboardingNote(self::LL.'summary.off')];
    }

    public function apply(array $submitted): void
    {
        $enabled = '1' === (string) (\is_scalar($submitted['enabled'] ?? null) ? $submitted['enabled'] : '');
        $preset = (string) ($submitted['preset'] ?? self::FULL);
        if (!\in_array($preset, [self::FULL, self::CUSTOM], true)) {
            throw new OnboardingValidationException('module:aiSuite.module.onboarding.error.invalidOption');
        }
        if (self::FULL === $preset) {
            $features = $this->allFeatures();
            $models = $this->allowedModels();
        } else {
            $features = array_values(array_diff(EditorGroupStep::checked($submitted['features'] ?? [], CheddiPermissionEnumeration::FEATURES), [CheddiPermissionEnumeration::INTERFACE]));
            $models = array_values(array_intersect(EditorGroupStep::checked($submitted['models'] ?? [], CheddiPermissionEnumeration::MODELS), $this->allowedModels()));
        }
        $group = $this->groupService->find();
        if (null === $group && $enabled) {
            throw new OnboardingValidationException(self::LL.'error.groupMissing');
        }
        $this->writeSettings($this->settingsFromChoices($submitted));
        if (null !== $group) {
            $this->groupService->updateMarked(
                [CheddiPermissionEnumeration::FEATURES, CheddiPermissionEnumeration::MODELS],
                $enabled ? [CheddiPermissionEnumeration::INTERFACE, ...$features, ...$models] : [],
            );
        }
    }

    protected function getExtensionKey(): string
    {
        return 'cheddi';
    }

    /**
     * @return list<OnboardingOption>
     */
    private function featureOptions(): array
    {
        return array_values(array_filter(
            EditorGroupStep::permissionOptions(CheddiPermissionEnumeration::FEATURES),
            static fn (OnboardingOption $option): bool => CheddiPermissionEnumeration::INTERFACE !== $option->value,
        ));
    }

    /**
     * @param array<string, mixed> $submitted
     *
     * @return array{chatForceGdpa: string, chatWriteMode: string}
     *
     * @throws OnboardingValidationException
     */
    private function settingsFromChoices(array $submitted): array
    {
        $region = (string) ($submitted['region'] ?? '');
        $writeMode = (string) ($submitted['writeMode'] ?? '');
        if (!\in_array($region, [self::EU, self::ALL], true) || !\in_array($writeMode, [self::WORKSPACE, self::LIVE], true)) {
            throw new OnboardingValidationException('module:aiSuite.module.onboarding.error.invalidOption');
        }

        return [
            'chatForceGdpa' => self::EU === $region && !$this->aiSuiteIsEuOnly() ? '1' : self::INHERIT,
            'chatWriteMode' => $writeMode === $this->mcpWriteMode() ? self::INHERIT : $writeMode,
        ];
    }

    private function effectiveWriteMode(): string
    {
        $writeMode = $this->setting('chatWriteMode', self::INHERIT);

        return \in_array($writeMode, [self::WORKSPACE, self::LIVE], true) ? $writeMode : $this->mcpWriteMode();
    }

    private function mcpWriteMode(): string
    {
        return self::LIVE === (string) ($this->settingsWriter->read('ai_suite_mcp')['mcpWriteMode'] ?? '') ? self::LIVE : self::WORKSPACE;
    }

    private function aiSuiteIsEuOnly(): bool
    {
        return '1' === (string) ($this->settingsWriter->read('ai_suite')['forceGdpa'] ?? '');
    }

    private function isEuOnly(): bool
    {
        return '1' === $this->setting('chatForceGdpa') || $this->aiSuiteIsEuOnly();
    }

    /**
     * @return list<OnboardingOption>
     */
    private function modelOptions(): array
    {
        $euOnly = $this->isEuOnly();
        $options = [];
        foreach (EditorGroupStep::permissionOptions(CheddiPermissionEnumeration::MODELS) as $option) {
            $key = substr($option->value, \strlen(CheddiPermissionEnumeration::MODELS) + 1);
            $blocked = $euOnly && ByomIdentifierUtility::PERMISSION !== $key && !$this->gdprModelPolicy->isCompliant($key);
            $options[] = new OnboardingOption($option->value, $option->label, $blocked ? self::LL.'model.notGdpr' : '', disabled: $blocked);
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    private function allowedModels(): array
    {
        return self::values(array_values(array_filter($this->modelOptions(), static fn (OnboardingOption $option): bool => !$option->disabled)));
    }

    /**
     * @return list<string>
     */
    private function allFeatures(): array
    {
        return self::values($this->featureOptions());
    }

    /**
     * @param list<OnboardingOption> $options
     *
     * @return list<string>
     */
    private static function values(array $options): array
    {
        return array_map(static fn (OnboardingOption $option): string => $option->value, $options);
    }
}
