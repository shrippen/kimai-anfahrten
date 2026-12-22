<?php

namespace KimaiPlugin\MileageBundle\EventSubscriber;

use App\Event\SystemConfigurationEvent;
use App\Form\Model\Configuration;
use App\Form\Model\SystemConfiguration as SystemConfigurationModel;
use KimaiPlugin\MileageBundle\Enum\GeocoderSource;
use KimaiPlugin\MileageBundle\Service\MileageConfiguration;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormTypeInterface;

class SystemConfigurationSubscriber implements EventSubscriberInterface
{
    /** Options of an amount or distance. */
    private const AMOUNT = ['scale' => 2, 'html5' => true, 'attr' => ['min' => 0, 'step' => 0.01]];

    public static function getSubscribedEvents(): array
    {
        return [
            SystemConfigurationEvent::class => ['onSystemConfiguration', 100],
        ];
    }

    public function onSystemConfiguration(SystemConfigurationEvent $event): void
    {
        $event->addConfiguration(
            (new SystemConfigurationModel('mileage'))
                ->setTranslation('mileage.settings_section')
                ->setTranslationDomain('messages')
                ->setConfiguration([
                    // no default: empty means "use the legal rate of the trip's year"
                    $this->field('mileage.rate_commute', NumberType::class, ['help' => 'mileage.rate_commute_help'] + self::AMOUNT),
                    $this->field('mileage.rate_business_car', NumberType::class, self::AMOUNT),
                    $this->field('mileage.rate_business_motorcycle', NumberType::class, self::AMOUNT),
                    $this->field('mileage.commute_cap', NumberType::class, self::AMOUNT),
                    $this->field('mileage.meal_partial', NumberType::class, self::AMOUNT),
                    $this->field('mileage.meal_full', NumberType::class, self::AMOUNT),
                    $this->field('mileage.journey_max_gap_days', IntegerType::class, ['help' => 'mileage.journey_max_gap_days_help']),
                    $this->field('mileage.dawarich_url', UrlType::class, ['help' => 'mileage.dawarich_url_help']),
                    $this->field('mileage.dawarich_user_url', CheckboxType::class, ['help' => 'mileage.dawarich_user_url_help']),
                    $this->field('mileage.approval_enabled', CheckboxType::class, ['help' => 'mileage.approval_enabled_help']),
                    $this->field('mileage.geocoder', ChoiceType::class, ['choices' => self::geocoders(), 'placeholder' => false, 'choice_translation_domain' => 'messages', 'help' => 'mileage.geocoder_help']),
                    $this->field('mileage.geocoder_url', UrlType::class, ['help' => 'mileage.geocoder_url_help']),
                    $this->field('mileage.map_tiles_url', TextType::class, ['help' => 'mileage.map_tiles_url_help']),
                    $this->field('mileage.map_attribution', TextType::class),
                    $this->field('mileage.update_check', CheckboxType::class, ['help' => 'mileage.update_check_help']),
                ])
        );

        $event->addConfiguration(
            (new SystemConfigurationModel('mileage_detection'))
                ->setTranslation('mileage.detection_section')
                ->setTranslationDomain('messages')
                ->setConfiguration([
                    $this->field('mileage.auto_detect', CheckboxType::class, ['help' => 'mileage.auto_detect_help']),
                    $this->field('mileage.dawarich_exclude_non_motorized', CheckboxType::class, ['help' => 'mileage.dawarich_exclude_non_motorized_help']),
                    $this->field('mileage.detect_stop_minutes', IntegerType::class, ['help' => 'mileage.detect_stop_minutes_help']),
                    $this->field('mileage.detect_min_km', NumberType::class, self::AMOUNT),
                    $this->field('mileage.place_radius', IntegerType::class, ['help' => 'mileage.place_radius_help']),
                ])
        );
    }

    /**
     * @return array<string, string> label => value
     */
    private static function geocoders(): array
    {
        $choices = [];
        foreach (GeocoderSource::cases() as $source) {
            $choices[$source->label()] = $source->value;
        }

        return $choices;
    }

    /**
     * One setting; label and default follow from its name.
     *
     * @param class-string<FormTypeInterface> $type
     * @param array<string, mixed> $options
     */
    private function field(string $name, string $type, array $options = []): Configuration
    {
        $field = (new Configuration($name))
            ->setLabel($name)
            ->setTranslationDomain('messages')
            ->setRequired(false)
            ->setType($type)
            ->setOptions($options);
        if (isset(MileageConfiguration::DEFAULTS[$name])) {
            $field->setValue(MileageConfiguration::DEFAULTS[$name]);
        }

        return $field;
    }
}
