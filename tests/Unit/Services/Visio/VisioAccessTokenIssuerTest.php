<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Visio;

use App\Services\Visio\Recording\SeanceRecordingWebhookService;
use App\Services\Visio\VisioAccessTokenIssuer;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le jeton d'accès à une salle Jitsi.
 *
 * ## Ce que ce jeton porte
 *
 * Depuis le passage de la visio sur `visio.klassci.com` avec `ENABLE_AUTH=1` et
 * `ENABLE_GUESTS=0`, aucune salle ne s'ouvre sans jeton signé. Ce jeton n'est
 * donc pas un confort : c'est la clé, et c'est le LMS qui la taille.
 *
 * ## L'invariant qui compte
 *
 * Le claim `room` porte le cloisonnement entre classes. Un jeton émis pour la
 * séance A ne doit JAMAIS ouvrir la séance B — et surtout jamais valoir `*`,
 * qui ouvrirait toutes les salles de l'établissement.
 *
 * ## Pourquoi la signature est écrite ici plutôt que déléguée
 *
 * On ne fait que SIGNER, jamais vérifier. Les failles classiques des jetons
 * (confusion d'algorithme, algorithme `none`, confusion de clé) vivent toutes
 * du côté de la vérification. Signer en HS256 est un `hash_hmac`, et le dépôt
 * le fait déjà ainsi pour le webhook d'enregistrement
 * ({@see SeanceRecordingWebhookService}).
 *
 * @see PRODUCTION_STANDARDS.md §1.2 (sécurité absolue) · §1.6 D (DI stricte)
 */
final class VisioAccessTokenIssuerTest extends TestCase
{
    /**
     * Valeur FICTIVE, et son intitulé le dit.
     *
     * Ce test portait auparavant la valeur RÉELLE de `JWT_APP_SECRET` du serveur
     * de production (commit `9f645fba`). Un secret de signature dans un fichier
     * versionné, c'est la capacité de forger un jeton modérateur pour n'importe
     * quelle salle de n'importe quel établissement.
     *
     * Le remplacer ici ne l'efface PAS de l'historique git : la valeur d'origine
     * doit être considérée comme compromise et avoir été renouvelée côté
     * prosody (`JWT_APP_SECRET`) et côté LMS (`JITSI_APP_SECRET`).
     *
     * Un test de signature n'a besoin que d'une clé stable — jamais d'une vraie.
     */
    private const SECRET = 'secret-de-test-jamais-utilise-en-production';

    private const APP_ID = 'lms-klassci';

    private const AUDIENCE = 'visio-klassci';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function issuer(?string $secret = self::SECRET): VisioAccessTokenIssuer
    {
        return new VisioAccessTokenIssuer(
            appId: self::APP_ID,
            appSecret: $secret,
            audience: self::AUDIENCE,
            xmppDomain: 'meet.jitsi',
        );
    }

    /** L'expiration n'est plus décidée par l'émetteur (#871) : l'appelant la fournit. */
    private function expiration(): CarbonInterface
    {
        return Carbon::now()->addHours(2);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(string $token): array
    {
        $parts = explode('.', $token);
        self::assertCount(3, $parts, 'Un JWT porte exactement trois segments.');

        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);
        self::assertIsString($json);

        $payload = json_decode($json, true);
        self::assertIsArray($payload);

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    // ───────────────────── L'invariant de cloisonnement ─────────────────────

    public function test_the_room_claim_is_the_exact_room_never_a_wildcard(): void
    {
        $token = $this->issuer()->issue('lms_abc123', 'Awa Traoré', 42, false, $this->expiration());

        $payload = $this->decodePayload($token);

        self::assertSame('lms_abc123', $payload['room']);
        self::assertNotSame('*', $payload['room'], 'Un joker ouvrirait TOUTES les salles.');
    }

    public function test_two_rooms_never_share_a_token(): void
    {
        $issuer = $this->issuer();

        $a = $this->decodePayload($issuer->issue('lms_classe_a', 'Awa', 42, false, $this->expiration()));
        $b = $this->decodePayload($issuer->issue('lms_classe_b', 'Awa', 42, false, $this->expiration()));

        self::assertNotSame($a['room'], $b['room']);
    }

    // ───────────────────── La signature ─────────────────────

    public function test_the_signature_is_verifiable_with_the_shared_secret(): void
    {
        $token = $this->issuer()->issue('lms_abc', 'Awa', 42, false, $this->expiration());

        [$header, $payload, $signature] = explode('.', $token);

        $expected = rtrim(strtr(base64_encode(
            hash_hmac('sha256', $header.'.'.$payload, self::SECRET, true)
        ), '+/', '-_'), '=');

        self::assertSame($expected, $signature);
    }

    public function test_a_tampered_payload_breaks_the_signature(): void
    {
        $token = $this->issuer()->issue('lms_abc', 'Awa', 42, false, $this->expiration());
        [$header, $payload, $signature] = explode('.', $token);

        // Un attaquant remplace la salle par un joker.
        $forged = rtrim(strtr(base64_encode('{"room":"*"}'), '+/', '-_'), '=');
        $recomputed = rtrim(strtr(base64_encode(
            hash_hmac('sha256', $header.'.'.$forged, self::SECRET, true)
        ), '+/', '-_'), '=');

        self::assertNotSame($signature, $recomputed);
    }

    public function test_the_algorithm_is_pinned_to_hs256(): void
    {
        $token = $this->issuer()->issue('lms_abc', 'Awa', 42, false, $this->expiration());
        $header = json_decode((string) base64_decode(strtr(explode('.', $token)[0], '-_', '+/'), true), true);

        self::assertIsArray($header);
        self::assertSame('HS256', $header['alg']);
        self::assertSame('JWT', $header['typ']);
    }

    // ───────────────────── Les claims attendus par prosody ─────────────────────

    public function test_issuer_audience_and_subject_match_the_server_configuration(): void
    {
        $payload = $this->decodePayload($this->issuer()->issue('lms_abc', 'Awa', 42, false, $this->expiration()));

        self::assertSame(self::APP_ID, $payload['iss'], 'Doit valoir JWT_APP_ID.');
        self::assertSame(self::AUDIENCE, $payload['aud'], 'Doit figurer dans JWT_ACCEPTED_AUDIENCES.');
        self::assertSame('meet.jitsi', $payload['sub'], 'XMPP_DOMAIN. Absent = rejet.');
    }

    /**
     * Un jeton sans expiration serait une clé perdue qui ouvre à vie. Son
     * expiration est EXACTEMENT celle que la fenêtre de la visio a décidée
     * (#871) : l'émetteur n'y ajoute ni n'y retire rien.
     */
    public function test_the_token_expires_exactly_when_told_and_is_not_valid_before_now(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-19 10:00:00', 'UTC'));
        $expiration = Carbon::parse('2026-11-19 15:05:00', 'UTC');

        $payload = $this->decodePayload($this->issuer()->issue('lms_abc', 'Awa', 42, false, $expiration));

        self::assertSame($expiration->getTimestamp(), $payload['exp']);
        self::assertIsInt($payload['nbf']);
        self::assertLessThanOrEqual(Carbon::now()->getTimestamp(), $payload['nbf']);
        self::assertSame(Carbon::now()->getTimestamp(), $payload['iat']);
    }

    /**
     * Un jeton déjà mort ouvrirait une porte qui se referme aussitôt, et prosody
     * le rejetterait sans message : l'émetteur refuse de le signer.
     *
     * @return iterable<string, array{string}>
     */
    public static function expirationsMortes(): iterable
    {
        yield 'maintenant' => ['2026-11-19 10:00:00'];
        yield 'une seconde avant' => ['2026-11-19 09:59:59'];
    }

    #[DataProvider('expirationsMortes')]
    public function test_an_expiry_that_is_not_in_the_future_is_refused_loudly(string $expiration): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-19 10:00:00', 'UTC'));

        $this->expectException(\RuntimeException::class);
        $this->issuer()->issue('lms_abc', 'Awa', 42, false, Carbon::parse($expiration, 'UTC'));
    }

    // ───────────────────── L'identité vient du serveur ─────────────────────

    public function test_the_displayed_identity_comes_from_the_payload_given_by_the_server(): void
    {
        $payload = $this->decodePayload(
            $this->issuer()->issue('lms_abc', 'Awa Traoré', 42, false, $this->expiration())
        );

        $user = $payload['context']['user'];
        self::assertIsArray($user);
        self::assertSame('Awa Traoré', $user['name']);
    }

    // ─────────────── #1925 : le compte, jamais l'e-mail ───────────────

    /**
     * #1925 : `context.user.id` relie le participant Jitsi au compte du LMS (« Donner la parole »).
     *
     * Une CHAÎNE, pas un nombre JSON : le module `presence_identity` de prosody recopie chaque clé de
     * `context.user` comme texte d'un élément XML (`util.lib.lua:501-511`), et les exemples de Jitsi
     * portent un identifiant textuel. Le front le compare à l'id du compte, en chaîne.
     */
    public function test_the_account_id_is_in_the_token_as_a_string(): void
    {
        $user = $this->decodePayload($this->issuer()->issue('lms_abc', 'Awa', 42, false, $this->expiration()))['context']['user'];

        self::assertIsArray($user);
        self::assertSame('42', $user['id']);
    }

    /**
     * #1925 : l'e-mail n'est plus dans le jeton. `presence_identity` recopie TOUT `context.user` dans
     * chaque présence, reçue par toute la salle : l'e-mail de chaque apprenant irait à tous ses
     * camarades. Ni prosody (vérification du jeton) ni le LMS ne le lisent.
     */
    public function test_the_email_is_never_in_the_token(): void
    {
        $token = $this->issuer()->issue('lms_abc', 'Awa', 42, true, $this->expiration());
        $user = $this->decodePayload($token)['context']['user'];

        self::assertIsArray($user);
        self::assertSame(['name', 'id', 'moderator'], array_keys($user));
        self::assertStringNotContainsString('@', (string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/'), true));
    }

    /** Deux comptes, deux identifiants : le lien compte ↔ participant ne se confond jamais. */
    public function test_two_accounts_never_share_an_id(): void
    {
        $issuer = $this->issuer();
        $a = $this->decodePayload($issuer->issue('lms_abc', 'Awa', 41, false, $this->expiration()))['context']['user'];
        $b = $this->decodePayload($issuer->issue('lms_abc', 'Awa', 42, false, $this->expiration()))['context']['user'];

        self::assertIsArray($a);
        self::assertIsArray($b);
        self::assertSame('41', $a['id']);
        self::assertSame('42', $b['id']);
    }

    public function test_moderator_is_false_for_a_plain_participant(): void
    {
        $payload = $this->decodePayload($this->issuer()->issue('lms_abc', 'Awa', 42, false, $this->expiration()));

        self::assertSame('false', $payload['context']['user']['moderator']);
    }

    public function test_moderator_is_true_only_when_the_caller_says_so(): void
    {
        $payload = $this->decodePayload($this->issuer()->issue('lms_abc', 'Prof', 42, true, $this->expiration()));

        self::assertSame('true', $payload['context']['user']['moderator']);
    }

    // ───────────────────── Configuration absente ─────────────────────

    /**
     * Sans secret, on ne peut pas signer. Émettre un jeton vide laisserait
     * l'élève devant une porte close sans explication : on refuse bruyamment.
     */
    public function test_issuing_without_a_secret_is_refused_loudly(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->issuer(secret: null)->issue('lms_abc', 'Awa', 42, false, $this->expiration());
    }

    public function test_is_configured_reports_the_missing_secret(): void
    {
        self::assertTrue($this->issuer()->isConfigured());
        self::assertFalse($this->issuer(secret: null)->isConfigured());
        self::assertFalse($this->issuer(secret: '')->isConfigured());
    }

    // ───────────────────── Encodage ─────────────────────

    /**
     * Le base64 standard produit `+`, `/` et `=`, qui cassent une URL. Un jeton
     * mal encodé serait rejeté par prosody sans message exploitable.
     */
    public function test_the_token_is_url_safe(): void
    {
        $token = $this->issuer()->issue('lms_abc', 'Prénom Accentué É', 42, true, $this->expiration());

        self::assertDoesNotMatchRegularExpression('#[+/=]#', $token);
        self::assertSame($token, rawurlencode($token));
    }
}
