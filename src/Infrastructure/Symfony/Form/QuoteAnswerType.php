<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Form;

use Nowo\CrmKitBundle\Application\Quote\QuoteAnswers;
use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The customer's answer on the public quote page (0.16.0): accept (name typed and the explicit tick) or reject (name
 * typed and an optional reason). The CSRF token uses the id `quotes.answer_csrf_token_id` (default `submit`), which the
 * host lists in `framework.csrf_protection.stateless_token_ids`: the same-origin check of Symfony's stateless token
 * manager, no session (the page stays cookie-free).
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class QuoteAnswerType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the fields of the decision (`accept` or `reject`).
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $this->withBuilder($builder, function () use ($options): void {
            $this->addTypedField('typed_name', TextType::class, ['label' => 'quote.answer.typed_name', 'help' => 'quote.answer.typed_name_help', 'attr' => ['maxlength' => 200, 'autocomplete' => 'name']]);
            if ($options['decision'] === 'accept') {
                $this->addTypedField('agree', CheckboxType::class, ['attr' => ['class' => ''], 'label' => 'quote.answer.agree', 'required' => true]);
            } else {
                $this->addTypedField('reason', TextareaType::class, ['label' => 'quote.answer.reason', 'required' => false, 'attr' => ['rows' => 3, 'maxlength' => QuoteAnswers::MAX_REASON]]);
            }
        });
    }

    /**
     * Array data, the stateless CSRF token id (see the class), decision `accept` or `reject`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => 'submit',
            'decision'           => 'accept',
            'allow_extra_fields' => false,
            'translation_domain' => TranslationDomain::NAME,
        ]);
        $resolver->setAllowedValues('decision', ['accept', 'reject']);
    }

    /**
     * Field names `crm_quote_answer[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'crm_quote_answer';
    }
}
