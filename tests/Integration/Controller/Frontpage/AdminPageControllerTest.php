<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Frontpage;

use App\Controller\Frontpage\AdminPageController;
use App\Entity\Application\Enums\Languages;
use App\Entity\Frontpage\Page;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\Frontpage\PageRepository;
use App\Service\Frontpage\PageImageStore;
use App\Tests\Integration\DatabaseTestCase;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use function count;
use function file_put_contents;
use function imagecolorallocate;
use function imagecreatetruecolor;
use function imagefilledrectangle;
use function imagejpeg;
use function json_decode;
use function preg_replace;
use function str_replace;
use function strval;
use function sys_get_temp_dir;
use function tempnam;
use function urlencode;

use const JSON_THROW_ON_ERROR;

/**
 * A custom page is addressed by its own words and its content is rendered as-is, which makes two things worth pinning:
 * that no two pages can have the same address, and that whatever is written into one has been through the
 * sanitizer before it is stored.
 *
 * The actions are invoked directly with the current user on the token storage, as the other admin tests do and for
 * the same reason: the session guard force-logs-out any session with no managed-session row behind it.
 */
final class AdminPageControllerTest extends DatabaseTestCase
{
    /** Shaped the way {@see \App\Controller\Application\HandlesFormFlowTrait::flowRun()} mints one. */
    private const string RUN = '00112233445566aa';

    public function testAPageIsWrittenChangedAndTakenDown(): void
    {
        $before = count($this->repository()->findAll());

        $this->write();

        self::assertCount(
            $before + 1,
            $this->repository()->findAll(),
        );

        $page = $this->written();
        self::assertSame(
            UserRoles::User,
            $page->requiredRole,
        );

        $this->revise(
            $page,
            ['title' => 'A changed page'],
        );
        self::assertSame(
            'A changed page',
            $page->title->getValueEN(),
        );

        $this->controller()->delete($page);
        self::assertCount(
            $before,
            $this->repository()->findAll(),
        );
    }

    /**
     * Content is stored in owned children, so a content-only save has to write the timestamp to the page row
     * itself, which is what the overview displays.
     */
    public function testAnEditThatOnlyChangesTheContentStillUpdatesTheLastEditedTimestamp(): void
    {
        $this->write();
        $page = $this->written();

        // Change detection compares database-converted values and this column stores whole seconds, so a change
        // within the same second is not detected; the stored value is therefore set an hour in the past first.
        $stale = new DateTimeImmutable('-1 hour');
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE page SET updatedat = :stale WHERE id = :id',
            [
                'stale' => $stale->format('Y-m-d H:i:s'),
                'id' => $page->id,
            ],
        );
        $this->entityManager->refresh($page);

        $this->revise(
            $page,
            ['title' => 'A changed title'],
        );

        // refresh() re-reads the row from the database, so the assertion is about what was stored.
        $this->entityManager->refresh($page);

        self::assertGreaterThan(
            $stale,
            $page->updatedAt,
        );
    }

    /**
     * Whatever the editor sends, what is stored has been through the sanitizer. This is the whole point of saving
     * through the service rather than straight from the form.
     */
    public function testWhatIsStoredHasBeenSanitised(): void
    {
        $this->write(['content' => '<p onclick="alert(1)">Hello</p><script>alert(2)</script>']);

        $stored = strval($this->written()->content->getValueEN());

        self::assertStringNotContainsString(
            'script',
            $stored,
        );
        self::assertStringNotContainsString(
            'onclick',
            $stored,
        );
        self::assertStringContainsString(
            'Hello',
            $stored,
        );
    }

    public function testTwoPagesCannotAnswerToTheSameAddress(): void
    {
        $this->write();
        $before = count($this->repository()->findAll());

        $response = $this->write(['title' => 'A second page']);

        self::assertCount(
            $before,
            $this->repository()->findAll(),
        );
        self::assertStringContainsString(
            'already answers to this address',
            strval($response->getContent()),
        );
    }

    /**
     * Editing a page has to leave it able to keep the address it already has, which naive uniqueness would refuse.
     */
    public function testAPageMayKeepItsOwnAddress(): void
    {
        $this->write();
        $page = $this->written();

        $this->revise(
            $page,
            ['title' => 'Still here'],
        );

        self::assertSame(
            'Still here',
            $page->title->getValueEN(),
        );
    }

    /**
     * A page under an address that is already a route of the application would never be reached, since those routes
     * are matched before the custom-page catch-all sees the request.
     */
    public function testAnAddressTheWebsiteAlreadyUsesIsRefused(): void
    {
        $before = count($this->repository()->findAll());

        $response = $this->write([
            'category' => 'career',
            'subCategory' => '',
            'name' => '',
        ]);

        self::assertCount(
            $before,
            $this->repository()->findAll(),
        );
        self::assertStringContainsString(
            'already answers to this address',
            strval($response->getContent()),
        );
    }

    /**
     * A page that is still being written has no id to file an upload under, so it waits under the run of the flow
     * writing it.
     */
    public function testAnUploadedImageComesBackAsAnAddress(): void
    {
        $url = $this->upload(['flow' => self::RUN]);

        self::assertMatchesRegularExpression(
            '#^/img/w1280/pages/images/pending/' . self::RUN . '/#',
            $url,
        );
    }

    public function testAnUploadForAPageIsFiledUnderThatPage(): void
    {
        $this->write();
        $page = $this->written();

        $url = $this->upload(['owner' => strval($page->id)]);

        self::assertMatchesRegularExpression(
            '#^/img/w1280/pages/images/' . $page->id . '/#',
            $url,
        );
    }

    /**
     * Nothing in the request names where the file belongs, and an image that cannot be told apart from another
     * page's is worse than an upload that did not happen.
     */
    public function testAnUploadThatNamesNoPageIsRefused(): void
    {
        $request = $this->uploadRequest([]);

        self::assertSame(
            Response::HTTP_BAD_REQUEST,
            $this->controller()->upload($request)->getStatusCode(),
        );
    }

    /**
     * What was uploaded while a page was being written follows it once it exists: the file moves into the page's own
     * directory and the content the editor wrote is pointed at where it now is.
     */
    public function testWhatWasUploadedWhileWritingFollowsThePage(): void
    {
        $url = $this->upload(['flow' => self::RUN]);

        $this->write(['content' => '<p><img src="' . $url . '"></p>']);
        $page = $this->written();

        $stored = 'pages/images/' . $page->id . '/';
        self::assertStringContainsString(
            $stored,
            strval($page->content->getValueEN()),
        );
        self::assertStringNotContainsString(
            'pending',
            strval($page->content->getValueEN()),
        );

        $images = self::getContainer()->get(PageImageStore::class)->list(strval($page->id));
        self::assertCount(
            1,
            $images,
        );
        self::assertStringStartsWith(
            $stored,
            $images[0]->path,
        );
    }

    public function testAnUploadWithoutAnImageIsRefused(): void
    {
        $request = new Request(
            request: [
                '_csrf_token' => 'csrf-token',
                'flow' => self::RUN,
            ],
            server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );
        $request->setMethod(Request::METHOD_POST);
        $this->authenticateAsBoard($request);

        self::assertSame(
            Response::HTTP_BAD_REQUEST,
            $this->controller()->upload($request)->getStatusCode(),
        );
    }

    /**
     * The browser is drawn from the directory rather than from the text, so an image the page no longer shows is
     * still on the screen to be put back. An image is only offered once the sizes the website serves it at have been
     * rendered; until then it is shown as being worked on and there is nothing to press.
     */
    public function testTheBrowserOffersAnImageOnlyOnceItIsReady(): void
    {
        $this->write();
        $page = $this->written();

        $url = $this->upload(['owner' => strval($page->id)]);
        $thumbnail = str_replace(
            '/w1280/',
            '/w320/',
            $url,
        );

        $waiting = $this->browser($page);
        self::assertStringContainsString(
            'The images of this page',
            $waiting,
        );
        self::assertStringContainsString(
            'Preparing the sizes',
            $waiting,
        );
        self::assertStringNotContainsString(
            $thumbnail,
            $waiting,
        );

        // What the renderer does when it is finished with the image.
        self::getContainer()->get(PageImageStore::class)->settle($this->storedPath($url));

        $ready = $this->browser($page);
        self::assertStringContainsString(
            $thumbnail,
            $ready,
        );
        self::assertStringNotContainsString(
            'Preparing the sizes',
            $ready,
        );
        self::assertStringNotContainsString(
            'Nothing has been uploaded',
            $ready,
        );
    }

    /**
     * The dialog listens for the renderer on the topic of the page it was opened for, and the layout is configured
     * to have the cookie authorize exactly that one.
     */
    public function testTheBrowserListensOnTheTopicOfItsOwnPage(): void
    {
        $this->write();
        $page = $this->written();

        // Protocol 1.0 uses 'match' instead of 'topic' for exact topic matches.
        self::assertStringContainsString(
            'match=' . urlencode('frontpage/page-images/' . $page->id),
            $this->browser($page),
        );
    }

    /**
     * Opening the editor without a run of the flow in the address starts one, so a reload of the first step stays in
     * the same run rather than beginning again underneath what has been typed.
     */
    public function testOpeningTheEditorStartsARunOfTheFlow(): void
    {
        $page = $this->seededPage();

        $request = new Request();
        $request->attributes->set(
            '_route',
            'admin/frontpage/pages/edit',
        );
        $request->attributes->set(
            '_route_params',
            ['page' => $page->id],
        );
        $this->authenticateAsBoard($request);

        $response = $this->controller()->edit(
            $request,
            $page,
        );

        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertMatchesRegularExpression(
            '#/admin/pages/\d+/edit\?flow=[0-9a-f]{16}$#',
            strval($response->headers->get('Location')),
        );
    }

    /**
     * A run that cannot name a directory gives the browser no topic to listen on, rather than one it invents.
     */
    public function testARunThatCannotNameADirectoryLeavesTheBrowserListeningToNothing(): void
    {
        $session = $this->session();

        // Handing in the address reaches the step that has the editor, under a run that names no directory.
        $address = new Request(
            query: ['flow' => 'not-a-run'],
            request: [
                'page_flow' => [
                    'address' => $this->address([]),
                    'next' => '',
                    '_csrf_token' => 'csrf-token',
                ],
            ],
            server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );
        $address->setMethod(Request::METHOD_POST);
        $address->setSession($session);
        $this->authenticateAsBoard($address);
        $this->controller()->create($address);

        $content = new Request(query: ['flow' => 'not-a-run']);
        $content->setSession($session);
        $this->authenticateAsBoard($content);

        $response = $this->controller()->create($content);

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'The images of this page',
            strval($response->getContent()),
        );
        self::assertMatchesRegularExpression(
            '/data-page-images-hub-url-value=""[\s>]/',
            strval($response->getContent()),
        );
    }

    /**
     * A file that is not an image is refused by the storage layer rather than stored and served as one later.
     */
    public function testAnUploadThatIsNotAnImageIsRefused(): void
    {
        $path = tempnam(
            sys_get_temp_dir(),
            'gewisweb-page-not-an-image',
        );
        self::assertIsString($path);
        file_put_contents(
            $path,
            'This is not an image.',
        );

        $request = new Request(
            request: [
                '_csrf_token' => 'csrf-token',
                'flow' => self::RUN,
            ],
            files: [
                'image' => new UploadedFile(
                    $path,
                    'notes.txt',
                    'text/plain',
                    null,
                    true,
                ),
            ],
            server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );
        $request->setMethod(Request::METHOD_POST);
        $this->authenticateAsBoard($request);

        $response = $this->controller()->upload($request);

        self::assertSame(
            Response::HTTP_BAD_REQUEST,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'cannot be used as an image on a page',
            strval($response->getContent()),
        );
    }

    /**
     * The editor's own upload is not loaded at all, so a file dropped into the text cannot put a picture in a page
     * before the website is able to serve it.
     */
    private function browser(Page $page): string
    {
        $session = $this->session();

        // Handing the address step in returns a redirect, so the step it moved to is read the way a browser reads
        // it: by asking for the page the redirect leads to.
        $this->controller()->edit(
            $this->step(
                $session,
                'address',
                $this->address([]),
                'next',
            ),
            $page,
        );

        return strval($this->controller()->edit(
            $this->openStep($session),
            $page,
        )->getContent());
    }

    /**
     * A plain request for whichever step the flow has moved to, which is what the redirect after a handed-in step
     * leads to.
     */
    private function openStep(FlashBagAwareSessionInterface $session): Request
    {
        $request = new Request(query: ['flow' => self::RUN]);
        $request->setSession($session);
        $this->authenticateAsBoard($request);

        return $request;
    }

    /**
     * The stored path an image URL was built from, which is everything after the variant.
     */
    private function storedPath(string $url): string
    {
        return strval(preg_replace(
            '#^/img/[^/]+/#',
            '',
            $url,
        ));
    }

    /**
     * @param array<string, string> $says where the image belongs
     */
    private function upload(array $says): string
    {
        $response = $this->controller()->upload($this->uploadRequest($says));

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );

        $body = json_decode(
            strval($response->getContent()),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        return strval($body['url']);
    }

    /**
     * @param array<string, string> $says
     */
    private function uploadRequest(array $says): Request
    {
        $request = new Request(
            request: ['_csrf_token' => 'csrf-token'] + $says,
            files: ['image' => $this->image()],
            server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );
        $request->setMethod(Request::METHOD_POST);
        $this->authenticateAsBoard($request);

        return $request;
    }

    private function controller(): AdminPageController
    {
        return self::getContainer()->get(AdminPageController::class);
    }

    private function seededPage(): Page
    {
        $page = $this->repository()->findPage(
            Languages::English,
            'association',
            null,
            null,
        );
        self::assertInstanceOf(
            Page::class,
            $page,
        );

        return $page;
    }

    private function repository(): PageRepository
    {
        return self::getContainer()->get(PageRepository::class);
    }

    private function written(): Page
    {
        $page = $this->repository()->findPage(
            Languages::English,
            'testing',
            'pages',
            'one',
        );
        self::assertInstanceOf(
            Page::class,
            $page,
        );

        return $page;
    }

    /**
     * Write a page the way the flow does: the address, then the content that finishes it. Both steps go through the
     * same session, which is where the flow keeps what has been filled in so far.
     *
     * @param array<string, string> $overrides
     */
    private function write(array $overrides = []): Response
    {
        $session = $this->session();

        $response = $this->controller()->create($this->step(
            $session,
            'address',
            $this->address($overrides),
            'next',
        ));

        if (!$this->passedTheAddressStep($response)) {
            return $response;
        }

        return $this->controller()->create($this->step(
            $session,
            'content',
            $this->content($overrides),
            'finish',
        ));
    }

    /**
     * @param array<string, string> $overrides
     */
    private function revise(
        Page $page,
        array $overrides = [],
    ): Response {
        $session = $this->session();

        $this->controller()->edit(
            $this->step(
                $session,
                'address',
                $this->address($overrides),
                'next',
            ),
            $page,
        );

        return $this->controller()->edit(
            $this->step(
                $session,
                'content',
                $this->content($overrides),
                'finish',
            ),
            $page,
        );
    }

    /**
     * A step that was handed in returns a redirect to the one the flow moved to, and a refused one renders itself
     * again, which is what shows that the flow never got past it.
     */
    private function passedTheAddressStep(Response $response): bool
    {
        return $response instanceof RedirectResponse;
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function address(array $overrides): array
    {
        $category = $overrides['category'] ?? 'testing';
        $subCategory = $overrides['subCategory'] ?? 'pages';
        $name = $overrides['name'] ?? 'one';

        return [
            'categoryNL' => $category,
            'categoryEN' => $category,
            'subCategoryNL' => $subCategory,
            'subCategoryEN' => $subCategory,
            'nameNL' => $name,
            'nameEN' => $name,
            'requiredRole' => UserRoles::User->value,
        ];
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function content(array $overrides): array
    {
        $title = $overrides['title'] ?? 'A page for testing';
        $content = $overrides['content'] ?? '<p>Hello</p>';

        return [
            'titleNL' => $title,
            'titleEN' => $title,
            'contentNL' => $content,
            'contentEN' => $content,
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    private function step(
        FlashBagAwareSessionInterface $session,
        string $step,
        array $fields,
        string $button,
    ): Request {
        $request = new Request(
            // The run the flow is kept under, which the controller would otherwise mint and redirect to. It is
            // shaped the way one is minted, because where an upload waits is named after it.
            query: ['flow' => self::RUN],
            request: [
                'page_flow' => [
                    $step => $fields,
                    $button => '',
                    '_csrf_token' => 'csrf-token',
                ],
            ],
            server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );
        $request->setMethod(Request::METHOD_POST);
        $request->setSession($session);
        $this->authenticateAsBoard($request);

        return $request;
    }

    private function session(): FlashBagAwareSessionInterface
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(
            FlashBagAwareSessionInterface::class,
            $session,
        );

        return $session;
    }

    private function authenticateAsBoard(Request $request): void
    {
        $user = $this->entityManager->getRepository(User::class)->find(8000);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $user,
            'main',
            ['ROLE_BOARD'],
        ));

        if (!$request->hasSession()) {
            $request->setSession($this->session());
        }

        self::getContainer()->get('request_stack')->push($request);
    }

    private function image(): UploadedFile
    {
        $path = tempnam(
            sys_get_temp_dir(),
            'gewisweb-page-image',
        );
        self::assertIsString($path);

        $image = imagecreatetruecolor(
            64,
            64,
        );
        self::assertNotFalse($image);
        $colour = imagecolorallocate(
            $image,
            0x30,
            0x60,
            0x90,
        );
        self::assertNotFalse($colour);
        imagefilledrectangle(
            $image,
            0,
            0,
            64,
            64,
            $colour,
        );
        imagejpeg(
            $image,
            $path,
        );

        return new UploadedFile(
            $path,
            'page.jpg',
            'image/jpeg',
            null,
            true,
        );
    }
}
