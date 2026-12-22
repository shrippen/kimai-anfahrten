<?php

namespace KimaiPlugin\MileageBundle\Controller;

use App\Controller\AbstractController;
use App\Entity\User;
use App\Pdf\HtmlToPdfConverter;
use App\Repository\UserRepository;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\ProvidedMeal;
use KimaiPlugin\MileageBundle\Enum\TaxProfile;
use KimaiPlugin\MileageBundle\Repository\PlaceRepository;
use KimaiPlugin\MileageBundle\Repository\ProvidedMealsRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use KimaiPlugin\MileageBundle\Service\MileageConfiguration;
use KimaiPlugin\MileageBundle\Service\MileagePages;
use KimaiPlugin\MileageBundle\Service\MonthLockService;
use KimaiPlugin\MileageBundle\Service\OvernightVisitChecker;
use KimaiPlugin\MileageBundle\Service\PlausibilityChecker;
use KimaiPlugin\MileageBundle\Service\TaxCalculator;
use KimaiPlugin\MileageBundle\Service\YearComparison;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Yearly overview for the tax return: EÜR (self-employed) or Anlage N (employee).
 */
#[Route(path: '/mileage/tax')]
#[IsGranted('mileage')]
class TaxReportController extends AbstractController
{
    use MileageUiTrait;
    use TargetUserTrait;

    public function __construct(
        private readonly TripRepository $tripRepository,
        private readonly UserRepository $userRepository,
        private readonly TaxCalculator $taxCalculator,
        private readonly PlausibilityChecker $plausibilityChecker,
        private readonly MileageConfiguration $configuration,
        private readonly HtmlToPdfConverter $pdfConverter,
        private readonly MileagePages $pages,
        private readonly OvernightVisitChecker $overnightChecker,
        private readonly ProvidedMealsRepository $mealsRepository,
        private readonly PlaceRepository $placeRepository,
        private readonly MonthLockService $lockService,
        private readonly YearComparison $yearComparison,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/{year}', name: 'mileage_tax_report', defaults: ['year' => null], requirements: ['year' => '\d{4}'], methods: ['GET'])]
    public function index(Request $request, ?int $year = null): Response
    {
        // Default to the previous year — that is the one usually being filed.
        $year ??= (int) date('Y') - 1;
        $user = $this->getTargetUser($request, $this->userRepository);
        $trips = $this->tripRepository->findByUserAndYear($user, $year);

        $profile = TaxProfile::tryFrom((string) $request->query->get('profile')) ?? $this->configuration->getTaxProfile($user);
        $summary = $this->summarize($user, $year, $profile, $trips);
        $format = (string) $request->query->get('format');
        $print = $format === 'print' || $format === 'pdf';

        $userParam = $user === $this->getUser() ? null : $user->getId();
        $profiles = [];
        foreach (TaxProfile::cases() as $case) {
            $profiles[$case->value] = $case->label();
        }
        $currentYear = (int) date('Y');

        $context = [
            'page_setup' => $this->pages->create('mileage_tax', 'mileage.menu.tax', (string) $year, [
                'user' => $userParam,
                'year' => $year,
                'profile' => $profile->value,
                'profiles' => $profiles,
            ]),
            'period' => [
                'prev' => $this->generateUrl('mileage_tax_report', ['year' => $year - 1, 'user' => $userParam, 'profile' => $profile->value]),
                'next' => $this->generateUrl('mileage_tax_report', ['year' => $year + 1, 'user' => $userParam, 'profile' => $profile->value]),
                'today' => $year === $currentYear ? null : $this->generateUrl('mileage_tax_report', ['year' => $currentYear, 'user' => $userParam, 'profile' => $profile->value]),
            ],
            'pdf' => $format === 'pdf',
            'year' => $year,
            'target_user' => $user,
            'trip_count' => \count($trips),
            'summary' => $summary,
            'meal_days' => $this->mealDays($user, $profile, $summary['meals']['days']),
            'meal_types' => ProvidedMeal::cases(),
            'user_param' => $userParam,
            'profile' => $profile,
            'profiles' => TaxProfile::cases(),
            'findings' => array_merge(
                $this->plausibilityChecker->check($user, $year, $trips),
                $this->plausibilityChecker->checkBookkeeping($user, $year, $trips)
            ),
            'print' => $print,
            'comparison' => $print ? null : $this->compare($user, $year, $profile, $trips, $summary),
        ];

        if ($format === 'pdf') {
            $html = $this->renderView('@Mileage/report/tax.html.twig', $context);
            $pdf = $this->pdfConverter->convertToPdf($html, ['format' => 'A4']);

            return new Response($pdf, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => \sprintf('attachment; filename="fahrtkosten-%d-%s.pdf"', $year, preg_replace('/[^A-Za-z0-9_-]/', '', $user->getUserIdentifier())),
            ]);
        }

        return $this->render('@Mileage/report/tax.html.twig', $context);
    }

    /**
     * The statement of one year, the same for the report and as the year before in the next one.
     *
     * @param Trip[] $trips trips of the year
     * @return array<string, mixed>
     */
    private function summarize(User $user, int $year, TaxProfile $profile, array $trips): array
    {
        // The evaluation checks overnight stays against Dawarich visits (the other summaries do not ask Dawarich);
        // that uses the user's Dawarich credentials, so only with the right to edit the trips.
        $confirm = $this->canEditTripsOf($user) ? $this->overnightChecker->forUser($user) : null;

        return $this->taxCalculator->summarize($trips, $year, $profile, $user->getDateTimezone(), $confirm, $this->mealsRepository->findMeals($user, $year), $this->placeRepository->findByUser($user), $this->tripRepository->findSharingRental($trips));
    }

    /**
     * @param Trip[] $trips
     * @param array<string, mixed> $summary
     * @return array<string, mixed>|null see report/_comparison.html.twig, null without trips in the year before and for a year to come
     */
    private function compare(User $user, int $year, TaxProfile $profile, array $trips, array $summary): ?array
    {
        $currentYear = (int) date('Y');
        $before = $year <= $currentYear ? $this->tripRepository->findByUserAndYear($user, $year - 1) : [];
        if ($before === []) {
            return null;
        }

        return [
            'year' => $year,
            'previous_year' => $year - 1,
            'running' => $year === $currentYear,
            'rows' => $this->yearComparison->rows($summary, $this->summarize($user, $year - 1, $profile, $before)),
            'months' => ['current' => $this->yearComparison->kmPerMonth($trips), 'previous' => $this->yearComparison->kmPerMonth($before)],
        ];
    }

    /**
     * Which meals were provided on the days of the meal allowance (form in the report).
     */
    #[Route(path: '/{year}/meals', name: 'mileage_tax_meals', requirements: ['year' => '\d{4}'], methods: ['POST'])]
    public function meals(Request $request, int $year): Response
    {
        $user = $this->getTargetUser($request, $this->userRepository);
        if (!$this->canEditTripsOf($user)) {
            throw $this->createAccessDeniedException();
        }
        $this->assertCsrf($request, 'mileage_tax_meals');

        $ticked = $request->request->all('meals');
        $days = [];
        foreach (explode(',', (string) $request->request->get('days')) as $day) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
            if ($date === false || $date->format('Y-m-d') !== $day || (int) $date->format('Y') !== $year) {
                throw $this->createNotFoundException('Not a day of this year');
            }
            if (!$this->lockService->mayChangeDay($user, $date)) {
                throw $this->createAccessDeniedException('This month of the logbook is closed.');
            }
            $names = \is_array($ticked[$day] ?? null) ? $ticked[$day] : [];
            $days[$day] = array_values(array_filter(ProvidedMeal::cases(), static fn (ProvidedMeal $meal) => \in_array($meal->value, $names, true)));
        }
        $this->mealsRepository->saveMeals($user, $year, $days);

        return $this->actionResult($request, $this->translator->trans('mileage.meal.provided.saved'), null, 'mileage_tax_report', [
            'year' => $year,
            'user' => $user === $this->getUser() ? null : $user->getId(),
            'profile' => TaxProfile::tryFrom((string) $request->query->get('profile'))?->value,
            '_fragment' => 'mileage-meals',
        ]);
    }

    /**
     * Days whose provided meals the current user may change: only for employees (they cut nothing otherwise), none on days without an allowance (three-month rule).
     *
     * @param list<array{date: string, three_month: bool, ...}> $days
     * @return list<string>
     */
    private function mealDays(User $user, TaxProfile $profile, array $days): array
    {
        if ($profile !== TaxProfile::EMPLOYEE || !$this->canEditTripsOf($user)) {
            return [];
        }
        $open = array_filter($days, fn (array $day) => !$day['three_month'] && $this->lockService->mayChangeDay($user, new \DateTimeImmutable($day['date'])));

        return array_column($open, 'date');
    }
}
