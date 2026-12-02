import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";

const source = readFileSync("public/offline-certificates.js", "utf8");
const match = source.match(/const money = \(fee\) => \{[\s\S]*?\n    \};/);

assert.ok(match, "offline certificate fee formatter not found");

const money = new Function(
    `return (${match[0].replace("const money = ", "").replace(/;\s*$/, "")})`,
)();

test("offline certificate fee formatter distinguishes null, zero, and paid fees", () => {
    assert.equal(money(null), "To be assessed");
    assert.equal(money(undefined), "To be assessed");
    assert.equal(money(0), "Free of Charge");
    assert.equal(money("0.00"), "Free of Charge");
    assert.equal(money(50), "₱50.00");
    assert.equal(money("75.00"), "₱75.00");
});

const clerkSource = readFileSync(
    "resources/js/pages/Clerk/Certificates.tsx",
    "utf8",
);
const previewSource = readFileSync(
    "resources/js/components/certificates/BrandedCertificatePreview.tsx",
    "utf8",
);
const clerkControllerSource = readFileSync(
    "app/Http/Controllers/Clerk/CertificateRequestController.php",
    "utf8",
);

test("clerk certificate previews gate payment lines behind confirmed payment data", () => {
    assert.match(previewSource, /hasConfirmedCertificatePayment\(payment\)/);
    assert.match(previewSource, /OR NUMBER:/);
    assert.match(previewSource, /AMOUNT PD\.:/);
    assert.equal(
        (
            clerkSource.match(
                /hasConfirmedCertificatePayment\(previewPayment\)/g,
            ) ?? []
        ).length >= 3,
        true,
    );
    assert.doesNotMatch(clerkSource, /Receipt Date \(optional\)/);
});

test("marriage cohabitation keeps the original upper-right control box and adds a separate lower-left payment box", () => {
    assert.match(previewSource, /confirmedPayment && !isMarriage/);
    assert.match(
        previewSource,
        /liveContent && isMarriage && confirmedPayment/,
    );
    assert.match(
        previewSource,
        /certificate-control-box certificate-payment-box/,
    );
    assert.match(
        previewSource,
        /certificate-payment-box \{ top: 219mm; left: 14mm/,
    );
    assert.match(previewSource, /O\.R NO\.:/);
    assert.match(previewSource, /O\.R DATE:/);
    assert.match(previewSource, /AMOUNT PD: P/);
});

test("payment confirmation uses the automatic collection date as the certificate OR date", () => {
    assert.doesNotMatch(
        clerkControllerSource,
        /'receipt_date' => \['nullable'/,
    );
    assert.doesNotMatch(
        clerkControllerSource,
        /collection_date' => \$validated\['receipt_date'\]/,
    );
    assert.match(
        clerkControllerSource,
        /'date' => \$collection\?->collection_date\?->format\('Y-m-d'\)/,
    );
});

test("clerk fee assessment supports paid and free workflows", () => {
    assert.match(clerkSource, /With Payment/);
    assert.match(clerkSource, /Free of Charge/);
    assert.match(clerkSource, /canRequestPayment &&/);
    assert.match(clerkSource, /canConfirmPayment &&/);
    assert.match(clerkSource, /request-payment/);
    assert.match(clerkSource, /Cancelled/);
});
