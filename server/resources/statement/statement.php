<?php
/**
 * The charges statement a rental closes with when Ledger is not installed. Plain PHP rendered
 * by StatementOnly: every value arrives as a prepared string and is escaped here with $e().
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
    h2 { font-size: 10.5pt; margin: 16pt 0 6pt; padding-bottom: 3pt; border-bottom: 1px solid #d1d5db; text-transform: uppercase; letter-spacing: 0.04em; page-break-after: avoid; }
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
    .footer { margin-top: 18pt; font-size: 7.5pt; color: #6b7280; }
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
            <div class="muted"><?= $e($d['issued_at']); ?></div>
        </td>
    </tr>
</table>

<h2>Rental</h2>
<table class="facts">
    <tr>
        <td>
            <div class="label">Customer</div>
            <div><strong><?= $e($d['customer']['name']); ?></strong></div>
            <?php foreach ($d['customer']['lines'] as $line) { ?><div class="muted"><?= $e($line); ?></div><?php } ?>
        </td>
        <td>
            <div class="label">Vehicle</div>
            <div><strong><?= $e($d['vehicle']); ?></strong></div>
            <div class="muted"><?= $e($d['period']); ?></div>
        </td>
    </tr>
</table>

<h2>Charges</h2>
<table class="lines">
    <tr><th>Item</th><th class="num">Quantity</th><th class="num">Price</th><th class="num">Tax</th><th class="num">Amount</th></tr>
    <?php foreach ($d['lines'] as $line) { ?>
        <tr>
            <td><?= $e($line['description']); ?></td>
            <td class="num"><?= $e($line['quantity']); ?></td>
            <td class="num"><?= $e($line['unit_price']); ?></td>
            <td class="num"><?= $e($line['tax_rate']); ?></td>
            <td class="num"><?= $e($line['amount']); ?></td>
        </tr>
    <?php } ?>
    <tr><td class="muted" colspan="4">Subtotal</td><td class="num"><?= $e($d['subtotal']); ?></td></tr>
    <tr><td class="muted" colspan="4">Tax</td><td class="num"><?= $e($d['tax']); ?></td></tr>
    <tr><td colspan="4"><strong>Total</strong></td><td class="num"><strong><?= $e($d['total']); ?></strong></td></tr>
    <?php if ($d['deposit_applied'] !== null) { ?>
        <tr><td class="muted" colspan="4">Paid from the deposit</td><td class="num">−<?= $e($d['deposit_applied']); ?></td></tr>
    <?php } ?>
    <tr class="total"><td colspan="4">Balance due</td><td class="num"><?= $e($d['balance']); ?></td></tr>
</table>

<div class="footer">This statement lists the rental's charges. It is not a tax invoice.</div>
</body>
</html>
