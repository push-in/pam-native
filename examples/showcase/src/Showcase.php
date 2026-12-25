<?php

declare(strict_types=1);

namespace App;

use Pam\Native\Component;
use Pam\Native\Element;
use Pam\Native\Http\Http;
use Pam\Native\InternalHttp\LocalTransport;
use Pam\Native\InternalHttp\Request as LocalRequest;
use Pam\Native\InternalHttp\Response as LocalResponse;
use Pam\Native\InternalHttp\Router as LocalRouter;
use Pam\Native\LocalFirst\LocalStore;
use Pam\Native\Routing\Navigation;
use Pam\Native\StatusBarAppearance;
use Pam\Native\Storage\Storage;
use Pam\Native\Style;
use Pam\Native\UI\Button;
use Pam\Native\UI\Column;
use Pam\Native\UI\Image;
use Pam\Native\UI\Input;
use Pam\Native\UI\NativeList;
use Pam\Native\UI\Row;
use Pam\Native\UI\SafeAreaView;
use Pam\Native\UI\Screen;
use Pam\Native\UI\Scroll;
use Pam\Native\UI\StatusBar;
use Pam\Native\UI\Text;

/**
 * The technical lab (`home` route). A component, so a press, an input or an
 * HTTP/storage callback that changes its properties renders it again: a
 * route closure returning an element is built once per route entry.
 */
final class Showcase extends Component
{
    private int $count = 0;
    private string $name = 'PHP';
    private string $networkStatus = 'HTTP has not run yet.';
    private string $storageStatus = 'Storage has not run yet.';
    private string $singularityStatus = 'Local-first and in-process HTTP are ready.';
    private readonly LocalStore $localStore;
    private readonly LocalTransport $localTransport;

    public function __construct()
    {
        $this->localStore = new LocalStore();
        $router = (new LocalRouter())->route(
            'POST',
            '/todos',
            static fn (LocalRequest $request): LocalResponse => LocalResponse::json([
                'accepted' => strlen($request->body) > 0,
            ]),
        );
        $this->localTransport = new LocalTransport($router);
    }

    public function render(): Element
    {
        return Screen::make(
            StatusBar::make(0xFF0F172A, StatusBarAppearance::Light),
            SafeAreaView::make(Scroll::make(
                Column::make(
                    Text::make('PAM NATIVE LAB')
                        ->key('eyebrow')
                        ->style(new Style(
                            height: 28,
                            textColor: 0xFF86EFAC,
                            fontSize: 13,
                            fontWeight: 700,
                            letterSpacing: 1.2,
                        )),
                    Row::make(
                        Button::make("Patch #{$this->count}")
                            ->key('counter')
                            ->accessibilityLabel('benchmark-counter')
                            ->style(new Style(
                                flexGrow: 1,
                                textColor: 0xFF052E16,
                                backgroundColor: 0xFF22C55E,
                                borderRadius: 10,
                                fontWeight: 700,
                            ))
                            ->onPress(function (): void {
                                $this->count++;
                            }),
                        Button::make('10K list')
                            ->key('details')
                            ->accessibilityLabel('benchmark-list-route')
                            ->style(new Style(
                                flexGrow: 1,
                                textColor: 0xFFF8FAFC,
                                backgroundColor: 0xFF334155,
                                borderRadius: 10,
                                fontWeight: 700,
                            ))
                            ->onPress(function (): void {
                                Navigation::push('details');
                            }),
                    )->key('actions')->style(new Style(height: 52, gap: 10)),
                    Row::make(
                        Button::make('PHP stream')
                            ->key('stream')
                            ->accessibilityLabel('benchmark-stream-route')
                            ->style(new Style(flexGrow: 1, textColor: 0xFFF8FAFC, backgroundColor: 0xFF334155, borderRadius: 10))
                            ->onPress(static function (): void {
                                Navigation::push('stream');
                            }),
                        Button::make('Photo list')
                            ->key('images')
                            ->accessibilityLabel('benchmark-images-route')
                            ->style(new Style(flexGrow: 1, textColor: 0xFFF8FAFC, backgroundColor: 0xFF334155, borderRadius: 10))
                            ->onPress(static function (): void {
                                Navigation::push('images');
                            }),
                    )->key('benchmark-routes')->style(new Style(height: 44, gap: 10)),
                    Row::make(
                        Button::make('Keyboard')
                            ->key('keyboard')
                            ->accessibilityLabel('benchmark-keyboard-route')
                            ->style(new Style(flexGrow: 1, textColor: 0xFFF8FAFC, backgroundColor: 0xFF334155, borderRadius: 10))
                            ->onPress(static function (): void {
                                Navigation::push('keyboard');
                            }),
                        Button::make('Animation')
                            ->key('animation')
                            ->accessibilityLabel('benchmark-animation-route')
                            ->style(new Style(flexGrow: 1, textColor: 0xFFF8FAFC, backgroundColor: 0xFF334155, borderRadius: 10))
                            ->onPress(static function (): void {
                                Navigation::push('animation');
                            }),
                        Button::make('Chat')
                            ->key('chat')
                            ->accessibilityLabel('benchmark-chat-route')
                            ->style(new Style(flexGrow: 1, textColor: 0xFFF8FAFC, backgroundColor: 0xFF334155, borderRadius: 10))
                            ->onPress(static function (): void {
                                Navigation::push('chat-stream');
                            }),
                    )->key('benchmark-routes-2')->style(new Style(height: 44, gap: 10)),
                    Text::make('PHP logic. Native pixels.')
                        ->key('title')
                        ->style(new Style(
                            height: 76,
                            textColor: 0xFFF8FAFC,
                            fontSize: 30,
                            fontWeight: 700,
                            lineHeight: 36,
                        )),
                    Text::make('Real Android views, persistent PHP and incremental C diffing.')
                        ->key('subtitle')
                        ->style(new Style(
                            height: 52,
                            textColor: 0xFFCBD5E1,
                            fontSize: 15,
                            lineHeight: 21,
                        )),
                    Row::make(
                        Column::make(
                            Text::make('10K')
                                ->style(new Style(height: 32, textColor: 0xFF86EFAC, fontSize: 22, fontWeight: 700)),
                            Text::make('recycled rows')
                                ->style(new Style(height: 24, textColor: 0xFFCBD5E1, fontSize: 13)),
                        )->style(new Style(
                            flexGrow: 1,
                            padding: 12,
                            gap: 2,
                            backgroundColor: 0xFF1E293B,
                            borderRadius: 12,
                            borderWidth: 1,
                            borderColor: 0xFF475569,
                        )),
                        Column::make(
                            Text::make('UI')
                                ->style(new Style(height: 32, textColor: 0xFF86EFAC, fontSize: 22, fontWeight: 700)),
                            Text::make('native thread')
                                ->style(new Style(height: 24, textColor: 0xFFCBD5E1, fontSize: 13)),
                        )->style(new Style(
                            flexGrow: 1,
                            padding: 12,
                            gap: 2,
                            backgroundColor: 0xFF1E293B,
                            borderRadius: 12,
                            borderWidth: 1,
                            borderColor: 0xFF475569,
                        )),
                    )->style(new Style(height: 84, gap: 10)),
                    Input::make($this->name)
                        ->key('name')
                        ->placeholder('Your name')
                        ->accessibilityLabel('Your name')
                        ->style(new Style(
                            height: 52,
                            paddingHorizontal: 14,
                            backgroundColor: 0xFF1E293B,
                            textColor: 0xFFF8FAFC,
                            borderRadius: 10,
                            borderWidth: 1,
                            borderColor: 0xFF475569,
                        ))
                        ->onChange(function (string $value): void {
                            $this->name = $value;
                        }),
                    Button::make('Tags, classes, props and slots')
                        ->key('tags')
                        ->style(new Style(
                            height: 50,
                            textColor: 0xFFF8FAFC,
                            backgroundColor: 0xFF1E293B,
                            borderRadius: 10,
                            borderWidth: 1,
                            borderColor: 0xFF475569,
                        ))
                        ->onPress(function (): void {
                            Navigation::push('tags');
                        }),
                    Text::make("Hello, {$this->name}.")
                        ->key('greeting')
                        ->style(new Style(height: 32, textColor: 0xFFF8FAFC, fontSize: 17)),
                    Button::make('Test HTTPS')
                        ->key('http')
                        ->style(new Style(height: 48))
                        ->onPress(function (): void {
                            $this->networkStatus = 'Loading…';
                            Http::get(
                                'https://httpbin.org/get',
                                function (\Pam\Native\Http\HttpResponse $response): void {
                                    $this->networkStatus = "HTTP {$response->statusCode}";
                                },
                            );
                        }),
                    Text::make($this->networkStatus)
                        ->key('network-status')
                        ->style(new Style(height: 28, textColor: 0xFFCBD5E1, fontSize: 13)),
                    Button::make('Persist counter')
                        ->key('storage')
                        ->style(new Style(height: 48))
                        ->onPress(function (): void {
                            Storage::set('count', (string) $this->count, function (): void {
                                $this->storageStatus = 'Counter persisted natively.';
                            });
                        }),
                    Text::make($this->storageStatus)
                        ->key('storage-status')
                        ->style(new Style(height: 28, textColor: 0xFFCBD5E1, fontSize: 13)),
                    Button::make('Run Singularity local flow')
                        ->key('singularity')
                        ->style(new Style(height: 48))
                        ->onPress(function (): void {
                            $record = $this->localStore->put('showcase', 'welcome', ['count' => $this->count]);
                            $response = $this->localTransport->send(new LocalRequest(
                                'POST',
                                '/todos',
                                body: json_encode($record->attributes, JSON_THROW_ON_ERROR),
                            ));
                            $this->singularityStatus = "Local v{$record->version}, internal HTTP {$response->status}, sockets: 0";
                        }),
                    Text::make($this->singularityStatus)
                        ->key('singularity-status')
                        ->style(new Style(height: 36, textColor: 0xFF86EFAC, fontSize: 13)),
                )->style(new Style(
                    padding: 20,
                    gap: 10,
                    backgroundColor: 0xFF0F172A,
                )),
            )->style(new Style(flexGrow: 1, backgroundColor: 0xFF0F172A)))
                ->style(new Style(flexGrow: 1, backgroundColor: 0xFF0F172A)),
        );
    }

    public static function details(): Element
    {
        $items = array_map(
            static fn (int $index): string => "Virtualized native row #{$index}",
            range(1, 10_000),
        );

        return Screen::make(
            SafeAreaView::make(Column::make(
                Row::make(
                    Button::make('Back')
                        ->key('back')
                        ->accessibilityLabel('benchmark-back')
                        ->style(new Style(width: 96))
                        ->onPress(static function (): void {
                            Navigation::back();
                        }),
                    Text::make('10,000 native rows')
                        ->key('details-title')
                        ->style(new Style(flexGrow: 1, fontSize: 20)),
                )->style(new Style(height: 52, gap: 12)),
                Image::make('https://picsum.photos/800/400')
                    ->key('hero')
                    ->accessibilityLabel('Remote showcase image')
                    ->style(new Style(height: 160)),
                NativeList::make($items)
                    ->key('large-list')
                    ->accessibilityLabel('benchmark-large-list')
                    ->rowHeight(48)
                    ->prefetch(12)
                    ->style(new Style(flexGrow: 1)),
            )->style(new Style(
                flexGrow: 1,
                padding: 16,
                gap: 8,
                backgroundColor: 0xFFFFFFFF,
            )))->style(new Style(flexGrow: 1, backgroundColor: 0xFFFFFFFF)),
        );
    }
}
