<?php

declare(strict_types=1);

namespace App\DataFixtures\Photo;

use App\DataFixtures\Activity\ActivityFixture;
use App\DataFixtures\Decision\ProjectionReferenceFixture;
use App\Entity\Activity\Activity;
use App\Entity\Application\Enums\StorageNamespace;
use App\Entity\Decision\AssociationYear;
use App\Entity\Decision\Member;
use App\Entity\Decision\Organ;
use App\Entity\Photo\Album;
use App\Entity\Photo\MemberTag;
use App\Entity\Photo\OrganTag;
use App\Entity\Photo\Photo;
use App\Entity\Photo\ProfilePhoto;
use App\Entity\Photo\Vote;
use App\Entity\Photo\WeeklyPhoto;
use App\Service\Application\FileStorage;
use App\Service\Application\ImageManagerProvider;
use App\Service\Photo\WeeklyPhotoService;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectManager;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Geometry\Point;
use Intervention\Image\Geometry\Rectangle;
use Intervention\Image\Typography\FontFactory;
use Override;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function abs;
use function assert;
use function count;
use function crc32;
use function file_put_contents;
use function intdiv;
use function intval;
use function min;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Seeds a photo tree so the authorization matrix (published/unpublished, sub-albums, member and organ tags, the
 * graduate-in-subtree rule), voting, the weekly photo and profile photos can all be exercised by integration tests and
 * browsed in dev.
 *
 * The core tree below is always seeded and is what the integration tests assert against:
 *   Gala 2024                (published)
 *     ├─ Gala 2024 - Dinner       (published)   a graduate is tagged here; twenty-four photos for the browser suite
 *     └─ Gala 2024 - Afterparty   (published)   a different graduate is tagged here
 *   Trip 2024                (published)         has the visible weekly photo
 *   Draft Album              (unpublished)
 *
 * The badge tree is dated relative to the seed time: parents eight days back, additions one day back, so the one-week
 * badge window separates them both in the dev stack and under a test's frozen clock. A test freezes the clock between
 * them rather than moving album data:
 *   Weekend                  (published)         Sunday was added seven days after the parent
 *   Talent Show              (published)         the album and its sub-album were both added in the recent week
 *   Reunion                  (published)         the addition is a grandchild
 *   Day Trip                 (published)         the only addition is a published album below an unpublished one
 *   Open Day                 (published)         the only addition is unpublished
 *
 * Outside the test environment a larger set of demo albums is added on top (see {@see loadDemoAlbums}) so the year
 * filter, month dividers, masonry grid and viewer paging can be browsed with realistic data.
 *
 * Images are generated on the fly rather than committed to the repository, so an album can contain two hundred photos
 * without shipping any binaries. The three graduate lidnrs below drive the graduate-subtree regression suite:
 * {@see GRADUATE_TAGGED_IN_SUBTREE} is tagged in a sub-album and must therefore be able to view the parent Gala album;
 * {@see GRADUATE_TAGGED_IN_OTHER_SUBALBUM} is tagged in the sibling sub-album (so may view Gala, but not the Dinner
 * sub-album on its own); and {@see GRADUATE_TAGGED_NOWHERE} is tagged nowhere and may view nothing.
 */
class PhotoFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    /** A graduate tagged in the Dinner sub-album, so must be able to view the parent Gala album. */
    public const int GRADUATE_TAGGED_IN_SUBTREE = 8155;

    /** A graduate tagged in the sibling Afterparty sub-album (inside the Gala tree, but not in Dinner's). */
    public const int GRADUATE_TAGGED_IN_OTHER_SUBALBUM = 8156;

    /** A graduate tagged nowhere, so may view no members-only album. */
    public const int GRADUATE_TAGGED_NOWHERE = 8157;

    /** Landscape, portrait and square shapes, so the masonry grid and viewer see a realistic mix of aspect ratios. */
    private const array SHAPES = [
        [
            1200,
            800,
        ],
        [
            800,
            1200,
        ],
        [
            1000,
            1000,
        ],
        [
            1280,
            720,
        ],
        [
            900,
            1200,
        ],
        [
            1200,
            900,
        ],
    ];

    /** Large enough to read on a fixture photo without the caption running off a narrow one. */
    private const int CAPTION_SIZE = 28;

    /**
     * How many distinct placeholders the demo albums draw between them.
     *
     * Drawing one image per photo is what the seed used to spend nearly all of its time on: close to a thousand demo
     * photos, at some seventy milliseconds each to rasterise and encode, and none of it interesting: they are flat
     * colour, a band and a caption. So the demo albums cycle through a fixed set instead, drawn once and reused,
     * which is a few seconds of the minute and a half `make seed` took. A multiple of the number of {@see SHAPES},
     * so every shape comes round as often as it did when each photo was drawn for itself, and enough of them that
     * the whole of {@see PALETTE} is reached and an album is not visibly the same picture twice over.
     *
     * Photos outside the demo albums (the tree the integration tests assert against, and all there is under `test`)
     * keep an image of their own, so what the tests see is unchanged.
     */
    private const int DEMO_PLACEHOLDERS = 48;

    /** Distinct background colours so generated thumbnails are told apart at a glance. */
    private const array PALETTE = [
        [
            198,
            40,
            40,
        ],
        [
            21,
            101,
            192,
        ],
        [
            46,
            125,
            50,
        ],
        [
            245,
            124,
            0,
        ],
        [
            106,
            27,
            154,
        ],
        [
            0,
            131,
            143,
        ],
        [
            55,
            71,
            79,
        ],
        [
            191,
            54,
            12,
        ],
    ];

    private int $photoCounter = 0;

    /**
     * The encoded bytes of each demo placeholder, keyed by its number, drawn the first time one is needed.
     *
     * @var array<int, string>
     */
    private array $demoImages = [];

    public function __construct(
        private readonly FileStorage $fileStorage,
        private readonly ImageManagerProvider $imageManagerProvider,
        private readonly WeeklyPhotoService $weeklyPhotoService,
        #[Autowire('%app.font%')]
        private readonly string $fontPath,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    #[Override]
    public function load(ObjectManager $manager): void
    {
        // The albums must all be in the same association year so the browsing tests can find them together.
        // The association year starts 01-07, so we anchor to that boundary.
        $currentAssocYear = AssociationYear::fromDate(new DateTimeImmutable())->getYear();
        // Both dates after July 1 to ensure they're in the same association year.
        $galaStart = new DateTimeImmutable($currentAssocYear . '-09-15 19:00:00');
        $tripStart = new DateTimeImmutable($currentAssocYear . '-11-20 10:00:00');
        $gala = $this->makeAlbum(
            'Gala 2024',
            true,
            null,
            $galaStart,
        );
        $manager->persist($gala);

        $dinner = $this->makeAlbum(
            'Gala 2024 - Dinner',
            true,
            $gala,
            $galaStart,
        );
        $manager->persist($dinner);

        $afterparty = $this->makeAlbum(
            'Gala 2024 - Afterparty',
            true,
            $gala,
            $currentAssocYear . '-09-15 23:00:00',
        );
        $manager->persist($afterparty);

        // A draft sub-album under a published parent, so counts can assert drafts are public-invisible.
        $galaDraft = $this->makeAlbum(
            'Gala 2024 - Draft',
            false,
            $gala,
            $currentAssocYear . '-09-16 03:00:00',
        );
        $manager->persist($galaDraft);

        $trip = $this->makeAlbum(
            'Trip 2024',
            true,
            null,
            $tripStart,
        );
        $manager->persist($trip);

        $secret = $this->makeAlbum(
            'Draft Album',
            false,
            null,
            $currentAssocYear . '-12-01 00:00:00',
        );
        $manager->persist($secret);
        $movieNight = $this->makeAlbum(
            'Movie Night',
            true,
            null,
            $currentAssocYear . '-10-15 21:00:00',
        );
        $movieNight->activity = $this->getReference(
            ActivityFixture::REFERENCE_MOVIE_NIGHT,
            Activity::class,
        );
        $manager->persist($movieNight);

        // The badge tree: a parent is dated eight days back and its additions one day back, so the badge service's
        // one-week window separates them whenever the seed is loaded, dev stack included.
        $badgeParentStart = '-8 days 12:00';
        $badgeAdditionStart = '-1 day 12:00';

        $weekend = $this->makeAlbum(
            'Weekend',
            true,
            null,
            $badgeParentStart,
        );
        $manager->persist($weekend);
        $weekendSaturday = $this->makeAlbum(
            'Weekend - Saturday',
            true,
            $weekend,
            $badgeParentStart,
        );
        $manager->persist($weekendSaturday);
        $weekendSunday = $this->makeAlbum(
            'Weekend - Sunday',
            true,
            $weekend,
            $badgeAdditionStart,
        );
        $manager->persist($weekendSunday);

        $talentShow = $this->makeAlbum(
            'Talent Show',
            true,
            null,
            $badgeAdditionStart,
        );
        $manager->persist($talentShow);
        $talentShowBackstage = $this->makeAlbum(
            'Talent Show - Backstage',
            true,
            $talentShow,
            $badgeAdditionStart,
        );
        $manager->persist($talentShowBackstage);

        $reunion = $this->makeAlbum(
            'Reunion',
            true,
            null,
            $badgeParentStart,
        );
        $manager->persist($reunion);
        $reunionDay = $this->makeAlbum(
            'Reunion - Day',
            true,
            $reunion,
            $badgeParentStart,
        );
        $manager->persist($reunionDay);
        $reunionEvening = $this->makeAlbum(
            'Reunion - Evening',
            true,
            $reunionDay,
            $badgeAdditionStart,
        );
        $manager->persist($reunionEvening);

        $dayTrip = $this->makeAlbum(
            'Day Trip',
            true,
            null,
            $badgeParentStart,
        );
        $manager->persist($dayTrip);
        $dayTripPhotos = $this->makeAlbum(
            'Day Trip - Photos',
            false,
            $dayTrip,
            $badgeParentStart,
        );
        $manager->persist($dayTripPhotos);
        $dayTripSelection = $this->makeAlbum(
            'Day Trip - Selection',
            true,
            $dayTripPhotos,
            $badgeAdditionStart,
        );
        $manager->persist($dayTripSelection);

        $openDay = $this->makeAlbum(
            'Open Day',
            true,
            null,
            $badgeParentStart,
        );
        $manager->persist($openDay);
        $manager->persist($this->makeAlbum(
            'Open Day - Photos',
            false,
            $openDay,
            $badgeAdditionStart,
        ));

        // Flush the albums first so their ids exist: photo originals are stored scoped per album.
        $manager->flush();

        // --- Dinner sub-album ---
        $dinnerPhoto = $this->makePhoto(
            $dinner,
            '-6 months 20:15',
        );
        $manager->persist($dinnerPhoto);
        // A graduate pinned to a point in the image, plus a whole-photo tag and an organ tag.
        $manager->persist($this->memberTag($dinnerPhoto, self::GRADUATE_TAGGED_IN_SUBTREE, 0.52, 0.41));
        $manager->persist($this->memberTag($dinnerPhoto, 8030, null, null));
        $manager->persist($this->organTag($dinnerPhoto, 'organ-getest'));

        $dinnerPhoto2 = $this->makePhoto(
            $dinner,
            '-6 months 20:45',
        );
        $manager->persist($dinnerPhoto2);
        $manager->persist($this->memberTag($dinnerPhoto2, 8031, null, null));

        // Further Dinner photos give the browser suite an album with several rows to scroll and deep-link into.
        for ($i = 0; $i < 22; ++$i) {
            $manager->persist($this->makePhoto(
                $dinner,
                sprintf(
                    '-6 months 21:%02d',
                    $i,
                ),
            ));
        }

        // --- Afterparty sub-album ---
        $afterPhoto = $this->makePhoto(
            $afterparty,
            '-6 months 23:50',
        );
        $manager->persist($afterPhoto);
        $manager->persist($this->memberTag($afterPhoto, self::GRADUATE_TAGGED_IN_OTHER_SUBALBUM, null, null));

        // --- Trip album (the public weekly photo is here) ---
        $tripPhoto = $this->makePhoto(
            $trip,
            '-3 months 14:00',
        );
        $manager->persist($tripPhoto);
        $manager->persist($this->memberTag($tripPhoto, 8030, 0.3, 0.6));
        $manager->persist($this->organTag($tripPhoto, 'organ-keur'));
        $manager->persist(new Vote($tripPhoto, $this->member(8025)));
        $manager->persist(new Vote($tripPhoto, $this->member(8026)));
        $manager->persist(new Vote($tripPhoto, $this->member(8027)));

        $tripPhoto2 = $this->makePhoto(
            $trip,
            '-3 months 15:30',
        );
        $manager->persist($tripPhoto2);
        $manager->persist(new Vote($tripPhoto2, $this->member(8028)));

        // --- Draft (unpublished) album ---
        $secretPhoto = $this->makePhoto(
            $secret,
            '-1 week 12:00',
        );
        $manager->persist($secretPhoto);
        $manager->persist($this->memberTag($secretPhoto, 8030, null, null));

        // --- Movie night album, linked to the activity ---
        $manager->persist($this->makePhoto(
            $movieNight,
            '-2 months 21:00',
        ));

        // --- Badge albums, one photo each so every published album has content of its own ---
        $manager->persist($this->makePhoto(
            $weekendSaturday,
            $badgeParentStart,
        ));
        $manager->persist($this->makePhoto(
            $weekendSunday,
            $badgeAdditionStart,
        ));
        $manager->persist($this->makePhoto(
            $talentShowBackstage,
            $badgeAdditionStart,
        ));
        $manager->persist($this->makePhoto(
            $reunionDay,
            $badgeParentStart,
        ));
        $manager->persist($this->makePhoto(
            $reunionEvening,
            $badgeAdditionStart,
        ));
        $manager->persist($this->makePhoto(
            $dayTripSelection,
            $badgeAdditionStart,
        ));

        // The visible weekly photo (from the trip) and an older hidden one (from the dinner), so the anonymous
        // frontpage visibility rule has both cases to exercise.
        $manager->persist($this->weeklyPhoto($tripPhoto, '-1 week', false));
        $manager->persist($this->weeklyPhoto($dinnerPhoto, '-5 months', true));

        // A profile photo for member 8030, taken from a photo they are tagged in.
        $profilePhoto = new ProfilePhoto();
        $profilePhoto->photo = $dinnerPhoto;
        $profilePhoto->member = $this->member(8030);
        $profilePhoto->dateTime = new DateTimeImmutable();
        $profilePhoto->explicit = false;
        $manager->persist($profilePhoto);

        if ('test' !== $this->environment) {
            $this->loadDemoAlbums($manager);
        }

        $manager->flush();

        // An album is added around the time of its event, so back-date createdAt to the album date. The "new album"
        // badge only marks additions from the last week, which would otherwise flag every freshly seeded album.
        assert($manager instanceof EntityManagerInterface);
        $manager->createQuery(
            'UPDATE ' . Album::class . ' a SET a.createdAt = a.startDateTime',
        )->execute();

        // Publish the visible photo of the week's public copy (needs the flushed photo id), so the anonymous frontpage
        // has a working example to serve; in production the weekly command writes this copy.
        $this->fileStorage->writeStream(
            $this->weeklyPhotoService->publicPathFor($tripPhoto),
            $this->fileStorage->readStream($tripPhoto->path),
        );
    }

    /**
     * Adds a broad spread of published albums across the last three association years and many months, with photo
     * counts from a handful up to two hundred, so every part of the browsing UI has realistic data to render.
     */
    private function loadDemoAlbums(ObjectManager $manager): void
    {
        // [name, days ago, number of photos]. The day offsets are chosen to fall in distinct months across three
        // association years, so both the year filter and the month dividers have something to separate.
        $albums = [
            [
                // Recent enough to still show the "new album" badge on the overview.
                'Introduction Camp',
                3,
                200,
            ],
            [
                'General Members Meeting',
                26,
                18,
            ],
            [
                'Symposium',
                54,
                40,
            ],
            [
                'Christmas Drinks',
                96,
                75,
            ],
            [
                'New Year\'s Dinner',
                128,
                30,
            ],
            [
                'Skitrip',
                165,
                120,
            ],
            [
                'Study Trip Lisbon',
                210,
                90,
            ],
            [
                'Spring Barbecue',
                250,
                24,
            ],
            [
                'Alumni Reunion',
                400,
                60,
            ],
            [
                'Anniversary Gala',
                445,
                150,
            ],
            [
                'Autumn Hike',
                505,
                12,
            ],
            [
                'Freshmen Weekend',
                760,
                45,
            ],
            [
                'Board Handover',
                815,
                8,
            ],
        ];

        foreach ($albums as [$name, $daysAgo, $count]) {
            $album = $this->makeAlbum(
                $name,
                true,
                null,
                sprintf(
                    '-%d days',
                    $daysAgo,
                ),
            );
            $manager->persist($album);
            $manager->flush();

            for ($i = 0; $i < $count; ++$i) {
                $manager->persist($this->makeDemoPhoto(
                    $album,
                    sprintf(
                        '-%d days +%d minutes',
                        $daysAgo,
                        $i * 3,
                    ),
                ));
            }
        }

        // One album that itself contains sub-albums, to exercise the sub-album count on the cards and the nested view.
        $festival = $this->makeAlbum(
            'Summer Festival',
            true,
            null,
            '-70 days',
        );
        $manager->persist($festival);
        $manager->flush();

        foreach (['Main Stage', 'Camping', 'After Movie'] as $day => $stage) {
            $subAlbum = $this->makeAlbum(
                'Summer Festival - ' . $stage,
                true,
                $festival,
                sprintf(
                    '-70 days +%d hours',
                    $day,
                ),
            );
            $manager->persist($subAlbum);
            $manager->flush();

            for ($i = 0; $i < 20; ++$i) {
                $manager->persist($this->makeDemoPhoto(
                    $subAlbum,
                    sprintf(
                        '-70 days +%d hours +%d minutes',
                        $day,
                        $i * 2,
                    ),
                ));
            }
        }
    }

    private function makeAlbum(
        string $name,
        bool $published,
        ?Album $parent,
        string|DateTimeImmutable $startDateTime,
    ): Album {
        $album = new Album();
        $album->name = $name;
        $album->published = $published;

        if ($startDateTime instanceof DateTimeImmutable) {
            $album->startDateTime = $startDateTime;
            $album->endDateTime = $startDateTime;
        } else {
            $album->startDateTime = new DateTimeImmutable($startDateTime);
            $album->endDateTime = new DateTimeImmutable($startDateTime);
        }

        if (null !== $parent) {
            $album->setParent($parent);
        }

        return $album;
    }

    private function makePhoto(
        Album $album,
        string $dateTime,
    ): Photo {
        ++$this->photoCounter;
        $shape = $this->photoCounter % count(self::SHAPES);

        return $this->storePhoto(
            $album,
            $dateTime,
            $shape,
            $this->drawImage(
                $shape,
                'Photo ' . $this->photoCounter,
            ),
        );
    }

    /**
     * A photo for a demo album, drawn from the fixed set of placeholders rather than given an image of its own; see
     * {@see DEMO_PLACEHOLDERS} for why.
     *
     * The photos of one album that use the same placeholder are stored as one file, since what is stored is
     * content-addressed and scoped to the album. That is the point rather than a side effect: they are the same
     * picture, and a seed has no reason to keep a thousand copies of fifty images.
     */
    private function makeDemoPhoto(
        Album $album,
        string $dateTime,
    ): Photo {
        ++$this->photoCounter;
        // The set is a multiple of the number of shapes, so this leaves the shape a photo is given exactly where
        // numbering every photo did.
        $placeholder = $this->photoCounter % self::DEMO_PLACEHOLDERS;
        $shape = $placeholder % count(self::SHAPES);

        return $this->storePhoto(
            $album,
            $dateTime,
            $shape,
            $this->demoImages[$placeholder] ??= $this->drawImage(
                $shape,
                sprintf(
                    'Photo %d of %d',
                    $placeholder + 1,
                    self::DEMO_PLACEHOLDERS,
                ),
            ),
        );
    }

    /**
     * Stores encoded image bytes the way an upload would and attaches a photo to the album it belongs to, which is what
     * scopes the stored path, so the album must already have an id by the time this is called.
     */
    private function storePhoto(
        Album $album,
        string $dateTime,
        int $shape,
        string $image,
    ): Photo {
        [
            $width, $height
        ] = self::SHAPES[$shape];

        $temporaryFile = tempnam(
            sys_get_temp_dir(),
            'gewisweb-fixture-photo',
        );
        if (false === $temporaryFile) {
            throw new RuntimeException('Cannot create a temporary file for a fixture image.');
        }

        file_put_contents(
            $temporaryFile,
            $image,
        );

        try {
            $stored = $this->fileStorage->store(
                StorageNamespace::PhotoOriginal,
                $temporaryFile,
                (string) $album->id,
            );
        } finally {
            unlink($temporaryFile);
        }

        $photo = new Photo();
        $photo->album = $album;
        $photo->path = $stored->path;
        $photo->dateTime = new DateTimeImmutable($dateTime);
        // Aspect ratio is height / width, matching the pre-migration convention.
        $photo->aspectRatio = $height / $width;

        return $photo;
    }

    /**
     * Draws a coloured placeholder image (a background band with a caption) in one of the {@see SHAPES} and returns
     * the encoded bytes. The caption is what makes an image's bytes unique, so content-addressed storage collapses
     * two of them into one file only where they are meant to be the same picture.
     */
    private function drawImage(
        int $shape,
        string $caption,
    ): string {
        [
            $width, $height
        ] = self::SHAPES[$shape];

        [
            $red,
            $green,
            $blue,
        ] = self::PALETTE[abs(crc32($caption)) % count(self::PALETTE)];

        $image = $this->imageManagerProvider->create()
            ->createImage(
                $width,
                $height,
            )
            ->fill($this->color(
                $red,
                $green,
                $blue,
            ));

        $bandTop = intval((float) $height * 0.72);
        $band = new Rectangle(
            $width,
            $height - $bandTop,
            new Point(
                0,
                $bandTop,
            ),
        );
        $band->setBackgroundColor($this->color(
            min(
                255,
                $red + 45,
            ),
            min(
                255,
                $green + 45,
            ),
            min(
                255,
                $blue + 45,
            ),
        ));
        $image->drawRectangle($band);

        $image->text(
            $caption,
            intdiv(
                $width,
                2,
            ),
            intdiv(
                $height,
                2,
            ),
            function (FontFactory $font): void {
                $font->filename($this->fontPath);
                $font->size(self::CAPTION_SIZE);
                $font->color('#ffffff');
                $font->align('center');
            },
        );

        return $image->encode(new JpegEncoder(quality: 82))->toString();
    }

    private function color(
        int $red,
        int $green,
        int $blue,
    ): string {
        return sprintf(
            '#%02x%02x%02x',
            $red,
            $green,
            $blue,
        );
    }

    private function memberTag(
        Photo $photo,
        int $lidnr,
        ?float $x,
        ?float $y,
    ): MemberTag {
        $tag = new MemberTag();
        $tag->photo = $photo;
        $tag->member = $this->member($lidnr);
        $tag->setPosition(
            $x,
            $y,
        );

        return $tag;
    }

    private function organTag(
        Photo $photo,
        string $organReference,
    ): OrganTag {
        $tag = new OrganTag();
        $tag->photo = $photo;
        $tag->organ = $this->getReference(
            $organReference,
            Organ::class,
        );

        return $tag;
    }

    private function weeklyPhoto(
        Photo $photo,
        string $week,
        bool $hidden,
    ): WeeklyPhoto {
        $weeklyPhoto = new WeeklyPhoto();
        $weeklyPhoto->photo = $photo;
        $weeklyPhoto->week = new DateTimeImmutable($week);
        $weeklyPhoto->hidden = $hidden;

        return $weeklyPhoto;
    }

    private function member(int $lidnr): Member
    {
        return $this->getReference(
            'member-' . $lidnr,
            Member::class,
        );
    }

    /**
     * @return array<array-key, class-string<Fixture>>
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
            ProjectionReferenceFixture::class,
            ActivityFixture::class,
        ];
    }

    /**
     * @return string[]
     */
    #[Override]
    public static function getGroups(): array
    {
        return ['application'];
    }
}
