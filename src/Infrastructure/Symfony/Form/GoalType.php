<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Form;

use Nowo\CrmKitBundle\Domain\Enum\GoalMetric;
use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\CrmKitBundle\Domain\Value\GoalTarget;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function array_combine;
use function array_filter;
use function array_values;

/**
 * A goal (0.17.0, FR-072): metric, assignee (a person of the owner picker or a team of the directory), period kind and
 * key, target (an amount and its currency for a money metric, a count otherwise), funnel (deal metrics) and name. The
 * rows that depend on the metric or the assignee kind follow FormKit's `visible_when` (every row is in the page without
 * JavaScript; the server ignores the rows that do not apply).
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class GoalType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<string, string> $metrics */
        $metrics = $options['metrics'];
        $money   = array_values(array_filter($metrics, static fn (string $m): bool => GoalMetric::from($m)->isMoney()));
        $count   = array_values(array_filter($metrics, static fn (string $m): bool => !GoalMetric::from($m)->isMoney()));
        $funnel  = array_values(array_filter($metrics, static fn (string $m): bool => GoalMetric::from($m)->takesFunnel()));
        /** @var list<string> $currencies */
        $currencies = $options['currencies'];
        $this->withBuilder($builder, function () use ($options, $metrics, $money, $count, $funnel, $currencies): void {
            $this->addTypedField('name', TextType::class, ['label' => 'goal.form.name', 'required' => false, 'attr' => ['maxlength' => 120]]);
            $this->addTypedField('metric', ChoiceType::class, ['label' => 'goal.form.metric', 'choices' => $metrics]);
            $this->addTypedField('assignee_kind', ChoiceType::class, ['label' => 'goal.form.assignee_kind', 'choices' => $options['teams'] === [] ? ['goal.assignee.actor' => 'actor'] : ['goal.assignee.actor' => 'actor', 'goal.assignee.team' => 'team'], 'expanded' => true]);
            $this->addTypedField('actor', ChoiceType::class, ['label' => 'goal.form.actor', 'choices' => $options['owners'], 'required' => false, 'placeholder' => 'goal.form.pick_actor', 'choice_translation_domain' => false, 'visible_when' => ['field' => 'assignee_kind', 'in' => ['actor']]]);
            if ($options['teams'] !== []) {
                $this->addTypedField('team', ChoiceType::class, ['label' => 'goal.form.team', 'choices' => $options['teams'], 'required' => false, 'placeholder' => 'goal.form.pick_team', 'choice_translation_domain' => false, 'visible_when' => ['field' => 'assignee_kind', 'in' => ['team']]]);
            }
            $this->addTypedField('period_kind', ChoiceType::class, ['label' => 'goal.form.period_kind', 'choices' => $options['kinds']]);
            $this->addTypedField('period_key', TextType::class, ['label' => 'goal.form.period_key', 'help' => 'goal.form.period_key_help', 'attr' => ['maxlength' => 7, 'pattern' => '[0-9]{4}-(0[1-9]|1[0-2])|[0-9]{4}-Q[1-4]|FY[0-9]{4}', 'autocomplete' => 'off', 'spellcheck' => 'false']]);
            if ($money !== []) {
                $this->addTypedField('amount', TextType::class, ['label' => 'goal.form.amount', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'maxlength' => 20, 'autocomplete' => 'off'], 'visible_when' => ['field' => 'metric', 'in' => $money]]);
                $this->addTypedField('currency', ChoiceType::class, ['label' => 'goal.form.currency', 'choices' => array_combine($currencies, $currencies), 'required' => false, 'choice_translation_domain' => false, 'visible_when' => ['field' => 'metric', 'in' => $money]]);
            }
            if ($count !== []) {
                $this->addTypedField('count', IntegerType::class, ['label' => 'goal.form.count', 'required' => false, 'attr' => ['min' => 1, 'max' => GoalTarget::MAX_COUNT], 'visible_when' => ['field' => 'metric', 'in' => $count]]);
            }
            if ($funnel !== [] && $options['funnels'] !== []) {
                $this->addTypedField('funnel', ChoiceType::class, ['label' => 'deal.funnel', 'choices' => $options['funnels'], 'required' => false, 'placeholder' => 'deal.filter.any_funnel', 'choice_translation_domain' => false, 'visible_when' => ['field' => 'metric', 'in' => $funnel]]);
            }
            if ($options['versioned'] === true) {
                $this->addTypedField('version', HiddenType::class, []);
            }
        });
    }

    /**
     * Array data, CSRF token `nowo_crm_kit_goal`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => 'nowo_crm_kit_goal',
            'metrics'            => [],
            'kinds'              => [],
            'owners'             => [],
            'teams'              => [],
            'funnels'            => [],
            'currencies'         => [],
            'versioned'          => false,
            'allow_extra_fields' => false,
            'translation_domain' => TranslationDomain::NAME,
        ]);
        $resolver->setAllowedTypes('currencies', 'string[]');
    }

    /**
     * Field names `crm_goal[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'crm_goal';
    }
}
