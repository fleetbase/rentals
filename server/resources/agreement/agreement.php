<?php
/**
 * The rental agreement, signed at check-out. Plain PHP rendered by AgreementRenderer:
 * every value arrives as a prepared string and is escaped here with $e().
 *
 * @var array<string, mixed> $d
 * @var callable             $e
 */
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title><?= $e($d['title']); ?></title>
<style>
    @page { margin: 18mm 16mm; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; color: #111827; line-height: 1.45; }
    h1 { font-size: 16pt; margin: 0 0 2pt; }
    h2 { font-size: 10.5pt; margin: 16pt 0 6pt; padding-bottom: 3pt; border-bottom: 1px solid #d1d5db; text-transform: uppercase; letter-spacing: 0.04em; }
    .muted { color: #6b7280; }
    .head { width: 100%; border-collapse: collapse; }
    .head td { vertical-align: top; }
    .right { text-align: right; }
    table.facts { width: 100%; border-collapse: collapse; }
    table.facts td { vertical-align: top; padding: 2pt 8pt 2pt 0; width: 50%; }
    .label { font-size: 7.5pt; color: #6b7280; text-transform: uppercase; letter-spacing: 0.05em; }
    table.lines { width: 100%; border-collapse: collapse; }
    table.lines th { text-align: left; font-size: 7.5pt; color: #6b7280; text-transform: uppercase; border-bottom: 1px solid #d1d5db; padding: 3pt 4pt; }
    table.lines td { padding: 3pt 4pt; border-bottom: 1px solid #f3f4f6; }
    table.lines .num { text-align: right; white-space: nowrap; }
    table.lines tr.total td { font-weight: bold; border-bottom: none; border-top: 1px solid #9ca3af; }
    ul { margin: 0; padding-left: 14pt; }
    .terms { white-space: pre-line; font-size: 8.5pt; }
    table.signatures { width: 100%; border-collapse: collapse; margin-top: 6pt; }
    table.signatures td { width: 50%; vertical-align: top; padding-right: 12pt; }
    .signature-box { height: 64pt; border-bottom: 1px solid #111827; margin-bottom: 4pt; }
    .signature-box img { max-height: 62pt; max-width: 100%; }
    .footer { margin-top: 18pt; font-size: 7.5pt; color: #6b7280; }
    /* A heading never ends a page: the signatures and their heading stay on one page. */
    .keep-together { page-break-inside: avoid; }
    h2 { page-break-after: avoid; }
</style>
</head>
<body>
<table class="head">
    <tr>
        <td>
            <h1><?= $e($d['title']); ?></h1>
            <div class="muted"><?= $e($d['company']); ?></div>
        </td>
        <td class="right">
            <div class="label">Rental</div>
            <div style="font-size: 12pt; font-weight: bold;"><?= $e($d['number']); ?></div>
            <div class="muted"><?= $e($d['signed_at']); ?></div>
        </td>
    </tr>
</table>

<h2>Parties</h2>
<table class="facts">
    <tr>
        <td>
            <div class="label">Customer</div>
            <div><strong><?= $e($d['customer']['name']); ?></strong></div>
            <?php foreach ($d['customer']['lines'] as $line) { ?><div class="muted"><?= $e($line); ?></div><?php } ?>
        </td>
        <td>
            <div class="label">Driver</div>
            <div><strong><?= $e($d['driver']['name']); ?></strong></div>
            <?php foreach ($d['driver']['lines'] as $line) { ?><div class="muted"><?= $e($line); ?></div><?php } ?>
        </td>
    </tr>
</table>

<h2>Vehicle and period</h2>
<table class="facts">
    <tr>
        <td>
            <div class="label">Vehicle</div>
            <div><strong><?= $e($d['vehicle']['name']); ?></strong></div>
            <?php foreach ($d['vehicle']['lines'] as $line) { ?><div class="muted"><?= $e($line); ?></div><?php } ?>
        </td>
        <td>
            <div class="label">Pick-up</div>
            <div><?= $e($d['period']['pickup']); ?></div>
            <div class="label" style="margin-top: 4pt;">Return due</div>
            <div><?= $e($d['period']['return']); ?></div>
            <?php foreach ($d['period']['lines'] as $line) { ?><div class="muted"><?= $e($line); ?></div><?php } ?>
        </td>
    </tr>
</table>

<h2>Price</h2>
<table class="lines">
    <tr><th>Item</th><th class="num">Amount</th></tr>
    <?php foreach ($d['price']['lines'] as $line) { ?>
        <tr><td><?= $e($line['description']); ?></td><td class="num"><?= $e($line['amount']); ?></td></tr>
    <?php } ?>
    <tr><td class="muted">Subtotal</td><td class="num"><?= $e($d['price']['subtotal']); ?></td></tr>
    <tr><td class="muted">Tax</td><td class="num"><?= $e($d['price']['tax']); ?></td></tr>
    <tr class="total"><td>Total</td><td class="num"><?= $e($d['price']['total']); ?></td></tr>
</table>
<?php foreach ($d['price']['notes'] as $note) { ?><div class="muted" style="margin-top: 4pt;"><?= $e($note); ?></div><?php } ?>

<h2>Condition at pick-up</h2>
<table class="facts">
    <tr>
        <td>
            <div class="label">Checklist</div>
            <?php if ($d['checklist']) { ?>
                <ul><?php foreach ($d['checklist'] as $item) { ?><li><?= $e($item); ?></li><?php } ?></ul>
            <?php } else { ?><div class="muted">No checklist.</div><?php } ?>
        </td>
        <td>
            <div class="label">Damage already on the vehicle</div>
            <?php if ($d['damages']) { ?>
                <ul><?php foreach ($d['damages'] as $damage) { ?><li><?= $e($damage); ?></li><?php } ?></ul>
            <?php } else { ?><div class="muted">None recorded.</div><?php } ?>
        </td>
    </tr>
</table>
<?php if ($d['notes'] !== '') { ?><div style="margin-top: 6pt;"><span class="label">Notes</span><div><?= $e($d['notes']); ?></div></div><?php } ?>

<?php if ($d['terms'] !== '') { ?>
<h2>Terms</h2>
<div class="terms"><?= $e($d['terms']); ?></div>
<?php } ?>

<div class="keep-together">
<h2>Signatures</h2>
<p>By signing, the customer accepts the vehicle in the condition recorded above, the price and the terms of this agreement.</p>
<table class="signatures">
    <tr>
        <td>
            <div class="signature-box"><?php if ($d['signatures']['customer']) { ?><img src="<?= $e($d['signatures']['customer']); ?>" alt="Customer signature"><?php } ?></div>
            <div><strong><?= $e($d['signatures']['customer_name']); ?></strong></div>
            <div class="muted">Customer · <?= $e($d['signed_at']); ?></div>
        </td>
        <td>
            <div class="signature-box"><?php if ($d['signatures']['staff']) { ?><img src="<?= $e($d['signatures']['staff']); ?>" alt="Staff signature"><?php } ?></div>
            <div><strong><?= $e($d['signatures']['staff_name']); ?></strong></div>
            <div class="muted">For <?= $e($d['company']); ?></div>
        </td>
    </tr>
</table>

<div class="footer">Signed electronically. The time, network address and device of the signing, and a fingerprint of this document, are kept with the rental.</div>
</div>
</body>
</html>
