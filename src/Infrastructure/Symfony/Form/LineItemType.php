<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Form;

use Nowo\CrmKitBundle\Application\Catalog\LineItemService;
use Nowo\CrmKitBundle\Application\Catalog\ProductReader;
use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\FormKitBundle\Form\FormOptionsTrait;
use Nowo\UiKitBundle\Form\ComboboxType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormTypeInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function is_string;

/**
 * A line item of a deal (0.14.0): on add a catalogue product (or none: a free line); name, quantity, unit price and
 * currency, a discount as a percent or an amount, tax rate, billing period; on edit the version. Fields left empty on
 * a product line take the product's values. The domain validates every value.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig(FormProfile::NAME)]
final class LineItemType extends AbstractType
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
            if ($options['versioned'] !== true) {
                // 0.15.0 (request 2026-11-29): a search-as-you-type picker (UiKit combobox on the products search
                // endpoint) instead of a select of the first 200 products. The value is the picked product's id, or
                // the typed name / SKU (resolved on the server; empty = a free line). Without JavaScript it is a text
                // field.
                $attr = ['maxlength' => 100, 'autocomplete' => 'off', 'spellcheck' => 'false', 'placeholder' => 'line_item.product_placeholder'];
                $base = ['label' => 'line_item.form.product', 'help' => 'line_item.form.product_help', 'required' => false, 'attr' => $attr];
                if (is_string($options['product_search'])) {
                    /** @var class-string<FormTypeInterface<mixed>> $combobox UiKit's combobox (a text field of string|null) */
                    $combobox = ComboboxType::class;
                    $this->addTypedField('product', $combobox, $base + ['url' => $options['product_search'], 'min_length' => ProductReader::PICK_MIN_QUERY, 'bundle' => TranslationDomain::NAME]);
                } else {
                    $this->addTypedField('product', TextType::class, $base);
                }
            }
            $this->addTypedField('name', TextType::class, ['label' => 'line_item.form.name', 'required' => false, 'attr' => ['maxlength' => LineItemService::MAX_NAME]]);
            $this->addTypedField('quantity', TextType::class, ['label' => 'line_item.form.quantity', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'pattern' => '[0-9]{1,6}([.][0-9]{1,4})?', 'maxlength' => 11]]);
            $this->addTypedField('unit_price', TextType::class, ['label' => 'line_item.form.unit_price', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'pattern' => '[0-9]{1,14}([.][0-9]{1,4})?', 'maxlength' => 19]]);
            $this->addTypedField('currency', TextType::class, ['label' => 'product.form.currency', 'required' => false, 'attr' => ['maxlength' => 3, 'pattern' => '[A-Z]{3}', 'autocapitalize' => 'characters', 'spellcheck' => 'false']]);
            $this->addTypedField('discount_percent', TextType::class, ['label' => 'line_item.form.discount_percent', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'pattern' => '[0-9]{1,3}([.][0-9]{1,2})?', 'maxlength' => 6]]);
            $this->addTypedField('discount_amount', TextType::class, ['label' => 'line_item.form.discount_amount', 'help' => 'line_item.form.discount_help', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'pattern' => '[0-9]{1,14}([.][0-9]{1,4})?', 'maxlength' => 19]]);
            $this->addTypedField('tax_rate', TextType::class, ['label' => 'product.form.tax_rate', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'pattern' => '[0-9]{1,3}([.][0-9]{1,4})?', 'maxlength' => 8]]);
            $this->addTypedField('recurring_period', ChoiceType::class, ['label' => 'product.form.recurring_period', 'required' => false, 'placeholder' => $options['versioned'] === true ? 'recurring.none' : 'line_item.form.period_default', 'choices' => ($options['versioned'] === true ? [] : ['recurring.none' => 'none']) + ProductType::periods()]);
            if ($options['versioned'] === true) {
                $this->addTypedField('version', HiddenType::class, []);
            }
        });
    }

    /**
     * Array data, CSRF token `nowo_crm_kit_line_item`; **(0.15.0)** `product_search`: the URL of the product picker
     * (null: a plain text field); `products` is ignored (kept for compatibility).
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class'         => null,
            'csrf_protection'    => true,
            'csrf_token_id'      => 'nowo_crm_kit_line_item',
            'versioned'          => false,
            'products'           => [],
            'product_search'     => null,
            'allow_extra_fields' => false,
            'translation_domain' => TranslationDomain::NAME,
        ]);
        $resolver->setAllowedTypes('product_search', ['null', 'string']);
    }

    /**
     * Field names `crm_line_item[...]`.
     */
    public function getBlockPrefix(): string
    {
        return 'crm_line_item';
    }
}
