<?php

/*
 * Seeds the end-to-end test data into a Kimai installation: users, preferences,
 * a team, API tokens, a customer/project and two timesheets.
 *
 * Usage: php tests/e2e/seed.php /path/to/kimai
 */

use App\Entity\AccessToken;
use App\Entity\Activity;
use App\Entity\Configuration;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Entity\UserPreference;
use KimaiPlugin\MileageBundle\Entity\MonthLock;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Enum\PlaceType;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Enum\VehicleType;

$kimai = $argv[1] ?? '';
require $kimai . '/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv($kimai . '/.env');
$kernel = new App\Kernel('prod', false);
$kernel->boot();
$container = $kernel->getContainer();
$em = $container->get('doctrine')->getManager();
$users = $em->getRepository(User::class);

$pref = static function (User $user, string $name, string $value) use ($em): void {
    $preference = $user->getPreference($name);
    if ($preference === null) {
        $preference = new UserPreference($name, $value);
        $user->addPreference($preference);
    }
    $preference->setValue($value);
    $em->persist($preference);
};

$approval = new Configuration();
$approval->setName('mileage.approval_enabled');
$approval->setValue('1');
$em->persist($approval);

// the admin uses a personal Dawarich URL (the simulated instance)
$userUrl = new Configuration();
$userUrl->setName('mileage.dawarich_user_url');
$userUrl->setValue('1');
$em->persist($userUrl);

$team = new Team('Außendienst');
$tz = new DateTimeZone('Europe/Berlin');

foreach (['admin' => ['http://127.0.0.1:8002', 'test-key', '8'], 'hans' => [null, null, null], 'tina' => [null, null, null]] as $name => [$url, $key, $km]) {
    $user = $users->findOneBy(['username' => $name]);
    $pref($user, '__wizards__', 'intro,profile');
    $pref($user, 'language', 'de');
    $pref($user, 'locale', 'de');
    $pref($user, 'timezone', 'Europe/Berlin');
    if ($url !== null) {
        $pref($user, 'mileage_dawarich_url', $url);
        // moved into kimai2_ext_mileage_user_secret by the DawarichKeyListener on flush
        $pref($user, 'mileage_dawarich_api_key', $key);
        $pref($user, 'mileage_commute_km', $km);
        $pref($user, 'mileage_license_plate', 'B-AB 123');
        // automatic detection off until its own test at the end (it would add the trips of the last week)
        $pref($user, 'mileage_auto_detect', '0');
    }
    $token = new AccessToken($user, 'e2e-token-' . $name . '-0123456789');
    $token->setName('e2e');
    $em->persist($token);

    if ($name === 'tina') {
        $team->addTeamlead($user);
    } elseif ($name === 'hans') {
        $team->addUser($user);
    }
}
$em->persist($team);

$customer = new Customer('ACME GmbH');
$customer->setCountry('DE');
$customer->setCurrency('EUR');
$customer->setTimezone('Europe/Berlin');
$customer->setAddressLine1('Kundenweg 1');
$customer->setPostCode('14467');
$customer->setCity('Potsdam');
$em->persist($customer);
$project = new Project();
$project->setName('Relaunch');
$project->setCustomer($customer);
$em->persist($project);
$activity = new Activity();
$activity->setName('Beratung');
$em->persist($activity);
$em->flush();

$admin = $users->findOneBy(['username' => 'admin']);
foreach ([['08:00', '12:00'], ['12:45', '16:00']] as [$begin, $end]) {
    $timesheet = new Timesheet();
    $timesheet->setUser($admin);
    $timesheet->setProject($project);
    $timesheet->setActivity($activity);
    $timesheet->setBegin(new DateTime('2026-09-21 ' . $begin, $tz));
    $timesheet->setEnd(new DateTime('2026-09-21 ' . $end, $tz));
    $timesheet->setDuration($timesheet->getEnd()->getTimestamp() - $timesheet->getBegin()->getTimestamp());
    $em->persist($timesheet);
}
$em->flush();

// hans' July is closed. Rentals: one in July, one in June that a trip of July is linked to, one in open May.
$hans = $users->findOneBy(['username' => 'hans']);
// 100 € over New Year, 100 km in each year
$tina = $users->findOneBy(['username' => 'tina']);
$overNewYear = (new Rental())->setUser($tina)->setProvider('New Year Rent')->setRentalCosts(100)->setStartDate(new DateTimeImmutable('2025-12-30'))->setEndDate(new DateTimeImmutable('2026-01-02'));
$em->persist($overNewYear);
foreach (['2025-12-30', '2026-01-02'] as $date) {
    $em->persist((new Trip())->setUser($tina)->setDate(new DateTimeImmutable($date))->setPurpose(TripPurpose::BUSINESS)->setVehicle(VehicleType::RENTAL_CAR)->setDistanceKm(100)->setDestination('Rostock')->setRental($overNewYear));
}
foreach (['Closed Rent' => ['07-10', '07-20'], 'Linked Rent' => ['06-28', '06-30'], 'Open Rent' => ['05-04', '05-06']] as $provider => [$start, $end]) {
    $rental = (new Rental())->setUser($hans)->setProvider($provider)->setRentalCosts(100)
        ->setStartDate(new DateTimeImmutable('2026-' . $start))->setEndDate(new DateTimeImmutable('2026-' . $end));
    $em->persist($rental);
    if ($provider === 'Linked Rent') {
        $em->persist((new Trip())->setUser($hans)->setDate(new DateTimeImmutable('2026-07-01'))->setDistanceKm(30)->setDestination('Rostock')->setRental($rental));
    }
}
// inactive, so that they are not preselected for the trips of other steps
foreach (['Closed Car' => '2026-07-02', 'Open Car' => '2026-05-02'] as $name => $date) {
    $vehicle = (new Vehicle())->setUser($hans)->setName($name)->setActive(false);
    $em->persist($vehicle);
    $em->persist((new Trip())->setUser($hans)->setDate(new DateTimeImmutable($date))->setDistanceKm(12)->setDestination('Potsdam')->setAssignedVehicle($vehicle));
}
$em->flush();
$em->persist(new MonthLock($hans, 2026, 7, $hans));

// places an earlier version of the plugin imported a second time (fake-dawarich): "Zuhause" has a trip in a
// year with a closed month, "Büro" in one without
$duplicate = static fn (int $id, string $name, PlaceType $type, float $latitude): Place => (new Place())->setUser($hans)->setName($name)->setType($type)
    ->setLatitude($latitude)->setLongitude(13.3)->setDawarichPlaceId($id);
$home = $duplicate(12, 'Zuhause', PlaceType::HOME, 52.52);
$office = $duplicate(13, 'Büro', PlaceType::CUSTOMER, 52.5);
$em->persist($home);
$em->persist($office);
foreach ([['2024-04-02', $home], ['2027-03-04', $office]] as [$date, $place]) {
    $em->persist((new Trip())->setUser($hans)->setDate(new DateTimeImmutable($date))->setDistanceKm(9)->setDestination($place->getName())->setEndPlace($place));
}
$em->persist(new MonthLock($hans, 2024, 4, $hans));
$em->flush();

echo "seeded\n";
