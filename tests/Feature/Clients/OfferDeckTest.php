<?php

declare(strict_types=1);

use App\Mcp\Servers\AimsServer;
use App\Modules\Agents\Support\AgentProvisioner;
use App\Modules\Clients\Mcp\Tools\OffersDeckGet;
use App\Modules\Clients\Mcp\Tools\OffersDeckSave;
use App\Modules\Clients\Models\OfferDeck;
use App\Modules\Clients\Support\Deck\Decks;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->f = makeOfferFixture();
    $this->offer = $this->f['offer'];
    $this->agent = app(AgentProvisioner::class)->create($this->f['workspace'], $this->f['user'], 'Comercial', null)['agent'];
    $this->save = fn (array $slides, array $extra = []) => AimsServer::actingAs($this->agent)->tool(OffersDeckSave::class, [
        'offer' => '2026-001',
        'slides' => array_map(fn ($html) => ['title' => 'Lámina', 'html' => $html], $slides),
    ] + $extra);
    $this->staffUrl = fn (OfferDeck $d) => "/offers/{$this->offer->id}/presentation/{$d->id}";
});

it('saves versions and fills prices from the offer', function () {
    AimsServer::actingAs($this->agent)->tool(OffersDeckGet::class, ['offer' => '2026-001'])->assertHasNoErrors()->assertSee('MARCADORES');
    ($this->save)(['<h1>Para {{cliente}}</h1>', '<h2>Precio</h2>{{paquetes}}<p>{{paquete:2.precio}} en {{paquete:2.plazo}}</p>'])
        ->assertHasNoErrors()->assertSee('El cliente no la ve');

    $deck = Decks::latest($this->offer);
    $this->actingAs($this->f['user'])->get(($this->staffUrl)($deck))->assertOk()
        ->assertSee('Para Clínica Ejemplo SL', false)->assertSee("1.200\u{00A0}€ en 20 días", false)->assertSee("1.700\u{00A0}€", false);

    // Prices follow the offer while it is a draft.
    $this->f['pkgB']->update(['price_cents' => 99950]);
    $this->get(($this->staffUrl)($deck))->assertSee("999,50\u{00A0}€ en 20 días", false);

    ($this->save)(['<h1>Hola</h1>'], ['position' => 1])->assertHasNoErrors();
    expect(Decks::latest($this->offer)->version)->toBe(2)->and(Decks::latest($this->offer)->slides)->toHaveCount(2)
        ->and(Decks::latest($this->offer)->slides[0]['html'])->toBe('<h1>Hola</h1>');
});

it('refuses anything that runs, asks for data or loads from outside', function (string $html) {
    ($this->save)([$html])->assertHasErrors();
    expect(OfferDeck::query()->count())->toBe(0);
})->with([
    '<script>alert(1)</script>', '<img src="https://espia.test/x.png" alt="">', '<p onclick="x()">a</p>', '<form><input></form>',
    '<iframe src="https://x.test"></iframe>', '<a href="javascript:alert(1)">a</a>', '<meta http-equiv="refresh" content="0;url=https://x.test">',
    '<p style="background:url(https://x.test/a)">a</p>', '<style>@import "https://x.test/a.css"</style>', '<svg><script>1</script></svg>',
    '<p>{{paquete:9.precio}}</p>', '<p>{{inventado}}</p>', '<svg><a href="javascript:1"><text>a</text></a></svg>',
]);

it('refuses a slide with more text than fits', function () {
    ($this->save)(['<p>Bien</p>', '<style>p{color:red}</style><p>'.str_repeat('palabra ', 151).'</p>'])->assertHasErrors(['Diapositiva 2: tiene 151 palabras']);
    ($this->save)(['<p>'.str_repeat('palabra ', 150).'</p>'])->assertHasNoErrors();
});

it('says until when the offer is valid', function () {
    ($this->save)(['<p>Oferta {{validez}}.</p>'])->assertHasNoErrors();
    $url = ($this->staffUrl)(Decks::latest($this->offer));
    $this->offer->update(['valid_until' => null]);
    $this->actingAs($this->f['user'])->get($url)->assertSee('Oferta sin fecha de caducidad.');
    $this->offer->update(['valid_until' => '2027-01-03']);
    $this->get($url)->assertSee('Oferta válida hasta el 3 de enero de 2027.');
});

it('closes what a slide leaves open and warns about typed prices', function () {
    ($this->save)(['</section></main><div><p>Solo 500 €'])->assertHasNoErrors()->assertSee('importes escritos a mano');
    expect(Decks::latest($this->offer)->slides[0]['html'])->toBe('<div><p>Solo 500 €</p></div>');
});

it('serves it isolated: opaque origin, no outside requests, only the player script', function () {
    ($this->save)(['<p>a</p>']);
    $csp = $this->actingAs($this->f['user'])->get(($this->staffUrl)(Decks::latest($this->offer)))->headers->get('Content-Security-Policy');
    expect($csp)->toContain("default-src 'none'")->toContain('sandbox allow-scripts')->toContain("script-src 'nonce-")
        ->not->toContain('allow-same-origin')->not->toContain('https:');
});

it('reaches the client only when a person shows it and the offer is sent', function () {
    ($this->save)(['<p>Versión uno</p>']);
    $one = Decks::latest($this->offer);
    $url = '/portal/ofertas/2026-001';
    $as = function (string $who) {
        $this->flushSession();
        $who === 'contact' ? app()->forgetInstance('current.workspace') : app()->instance('current.workspace', $this->f['workspace']);

        return $this->actingAs($this->f[$who]);
    };

    $as('user')->post(($this->staffUrl)($one).'/share')->assertRedirect();
    $as('contact')->get("{$url}/presentacion")->assertNotFound(); // still a draft offer
    sendOffer($this->offer);
    $as('contact')->get($url)->assertInertia(fn ($p) => $p->where('deck_url', "{$url}/presentacion"));
    $this->get("{$url}/presentacion")->assertOk()->assertSee('Versión uno');

    // A new version stays with the team until it is shown.
    ($this->save)(['<p>Versión dos</p>']);
    $as('contact')->get("{$url}/presentacion")->assertSee('Versión uno')->assertDontSee('Versión dos');
    $this->get(($this->staffUrl)(Decks::latest($this->offer)))->assertRedirect('/portal');

    $as('user')->get("/offers/{$this->offer->id}")->assertInertia(fn ($p) => $p->where('deck.version', 2)->where('deck.shared_version', 1));
    $this->post(($this->staffUrl)(Decks::latest($this->offer)).'/share')->assertRedirect();
    $as('contact')->get("{$url}/presentacion")->assertSee('Versión dos');
    $as('user')->delete("/offers/{$this->offer->id}/presentation/share")->assertRedirect();
    $as('contact')->get("{$url}/presentacion")->assertNotFound();
});

it('is not for guests, other workspaces or another offer\'s deck', function () {
    ($this->save)(['<p>a</p>']);
    $deck = Decks::latest($this->offer);
    $this->actingAs(addMember($this->f, 'guest'))->post(($this->staffUrl)($deck).'/share')->assertForbidden();
    $this->flushSession();
    $other = makeWorkspaceFixture(['team' => ['key' => 'OTR']]);
    $this->actingAs($other['user'])->get(($this->staffUrl)($deck))->assertNotFound();
    $this->post(Decks::uploadUrl($this->offer, $other['user']->id), ['file' => UploadedFile::fake()->image('a.png')])->assertNotFound();
});

it('embeds uploaded images, and only real ones of this offer', function () {
    $url = Decks::uploadUrl($this->offer, $this->agent->id);
    $id = $this->post($url, ['file' => UploadedFile::fake()->image('captura.png', 20, 20)])->assertCreated()->json('id');
    $this->post($url, ['file' => UploadedFile::fake()->createWithContent('x.png', '<svg onload="1"/>')])->assertUnprocessable();

    ($this->save)(['<img src="{{imagen:999}}" alt="">'])->assertHasErrors();
    ($this->save)(["<img src=\"{{imagen:{$id}}}\" alt=\"Captura\">"])->assertHasNoErrors();
    $this->actingAs($this->f['user'], 'web')->get(($this->staffUrl)(Decks::latest($this->offer)))->assertOk()->assertSee('src="data:image/png;base64,', false);
});

it('only takes images through a live link, for that offer and a current member', function () {
    $file = fn () => ['file' => UploadedFile::fake()->image('a.png')];
    $url = Decks::uploadUrl($this->offer, $this->agent->id);
    $this->post("/api/offers/{$this->offer->id}/images", $file())->assertForbidden();
    $this->post(str_replace("offers/{$this->offer->id}/", 'offers/999/', $url), $file())->assertForbidden();
    $this->post(str_replace("user={$this->agent->id}", "user={$this->f['user']->id}", $url), $file())->assertForbidden();
    $this->post(Decks::uploadUrl($this->offer, $this->f['contact']->id), $file())->assertNotFound();

    $this->agent->forceFill(['disabled_at' => now()])->save();
    $this->post($url, $file())->assertNotFound();
    $this->agent->forceFill(['disabled_at' => null])->save();
    $this->travel(31)->minutes();
    $this->post($url, $file())->assertForbidden();
});

it('quotes what was frozen on sending, like the offer page', function () {
    ($this->save)(['<p>{{paquete:2.precio}} y {{total}}</p>']);
    sendOffer($this->offer);
    $this->f['pkgB']->refresh()->update(['price_cents' => 1]);
    $this->actingAs($this->f['user'])->get(($this->staffUrl)(Decks::latest($this->offer)))
        ->assertSee("1.200\u{00A0}€ y 1.700\u{00A0}€", false);
});
