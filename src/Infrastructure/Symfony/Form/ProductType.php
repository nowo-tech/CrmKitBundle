<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Form;

use Nowo\CrmKitBundle\Application\Catalog\ProductService;
use Nowo\CrmKitBundle\Domain\Enum\RecurringPeriod;
use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\CrmKitBundle\Domain\Value\Sku;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A catalogue product (0.14.0): name, SKU, description, unit price (a decimal in the currency's minor unit) and
 * currency, tax rate (percent), billing period (none: one-off); on edit the archive flag and the version. The domain
 * validates every value (the controller parses the amounts exactly, never as floats).
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class ProductType extends AbstractType
{
    use FormOptionsTrait;

    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $this->withBuilder($builder, function () use ($options): void {
            $this->addTypedField('name', TextType::class, ['label' => 'product.form.name', 'attr' => ['maxlength' => ProductService::MAX_NAME]]);
            $this->addTypedField('sku', TextType::class, ['label' => 'product.form.sku', 'required' => false, 'attr' => ['maxlength' => Sku::MAX, 'autocapitalize' => 'off', 'spellcheck' => 'false']]);
            $this->addTypedField('unit_price', TextType::class, ['label' => 'product.form.unit_price', 'help' => 'product.form.unit_price_help', 'attr' => ['inputmode' => 'decimal', 'pattern' => '[0-9]{1,14}([.][0-9]{1,4})?', 'maxlength' => 19]]);
            $this->addTypedField('currency', TextType::class, ['label' => 'product.form.currency', 'attr' => ['maxlength' => 3, 'pattern' => '[A-Z]{3}', 'autocapitalize' => 'characters', 'spellcheck' => 'false']]);
            $this->addTypedField('tax_rate', TextType::class, ['label' => 'product.form.tax_rate', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'pattern' => '[0-9]{1,3}([.][0-9]{1,4})?', 'maxlength' => 8]]);
            $this->addTypedField('recurring_period', ChoiceType::class, ['label' => 'product.form.recurring_period', 'required' => false, 'placeholder' => 'recurring.none', 'choices' => self::periods()]);
            $this->addTypedField('description', TextareaType::class, ['label' => 'product.form.description', 'required' => false, 'attr' => ['rows' => 3, 'maxlength' => ProductService::MAX_DESCRIPTION]]);
            if ($options['versioned'] === true) {
                $this->addTypedField('archived', CheckboxType::class, ['attr' => ['class' => ''], 'label' => 'product.form.archived', 'required' => false]);
                $this->addTypedField('version', HiddenType::class, []);
            }
        });
    }

    /**
     * The billing period choices: label => key.
     *
     * @return array<string, string>
     */
    public static function periods(): array
    {
        $choices = [];
        foreach (RecurringPeriod::cases() as $period) {
            $choices['recurring.' . $period->value] = $period->value;
        }

        return $choices;
    }

    /**
     * Array data, CSRF token `nowo_crm_kit_product`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => 'nowo_crm_kit_product',
            'versioned'          => false,
            'allow_extra_fields' => false,
            'translation_domain' => TranslationDomain::NAME,
        ]);
    }

    /**
     * Field names `crm_product[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'crm_product';
    }
}
