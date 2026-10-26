{{-- The POS till (spec §6.4); behaviour in resources/zanix/pos.js. --}}
<div class="zx-pos-bar">
    <div class="zx-pos-tabs">
        <button type="button" class="zx-pos-tab is-current" x-text="cfg.t.cart + ' · ' + money(due())"></button>
        {{-- Not "cart": a loop variable would hide the till's own cart from its methods. --}}
        <template x-for="heldCart in held" :key="heldCart.id">
            <button type="button" class="zx-pos-tab" @click="resume(heldCart.id)" x-text="cfg.t.held + ' ' + time(heldCart.createdAt) + ' · ' + money(localTotal(heldCart))"></button>
        </template>
    </div>
    <div class="zx-pos-status">
        <span class="zx-pos-offline" x-show="!online" x-cloak x-text="cfg.t.offline + ' · ' + cfg.t.offlineMode"></span>
        <span class="zx-pos-waiting" x-show="waiting" x-cloak x-text="cfg.t.waiting.replace(':count', waiting)"></span>
        <span x-text="status"></span>
        <span class="zx-pos-shift" x-text="cfg.profile.name + ' · ' + cfg.shift.name"></span>
    </div>
</div>

<div class="zx-pos-main">
    <section class="zx-pos-left">
        <div class="zx-pos-scan" :class="{ 'is-price': mode === 'price', 'is-return': mode === 'return', 'is-serial': awaitSerial }">
            <input x-ref="scan" type="text" autocomplete="off" spellcheck="false" x-model="search"
                   :placeholder="awaitSerial ? cfg.t.scanSerial.replace(':item', awaitSerial.name) : (mode === 'price' ? cfg.t.scanToCheck : (mode === 'return' ? (returnSale?.noReceipt ? cfg.t.scanReturned : cfg.t.receiptNo) : cfg.t.scan))"
                   @keydown.enter.prevent="enter()" @keydown.arrow-down.prevent="moveSuggestion(1)" @keydown.arrow-up.prevent="moveSuggestion(-1)" @input="suggest()">
            <ul class="zx-pos-suggest" x-show="suggestions.length" x-cloak>
                <template x-for="(item, i) in suggestions" :key="item.id">
                    <li :class="{ 'is-active': i === suggestion }" @mousedown.prevent="add(item, 1); search = ''; suggestions = []">
                        <span x-text="item.name"></span><span class="zx-muted" x-text="item.code + ' · ' + money(item.price)"></span>
                    </li>
                </template>
            </ul>
        </div>

        <div class="zx-pos-message" x-show="message" x-cloak :class="'is-' + (message?.type || 'info')" x-text="message?.text"></div>

        {{-- Price check --}}
        <div class="zx-pos-card" x-show="priceCard" x-cloak>
            <div class="zx-pos-card-title" x-text="priceCard?.item_name"></div>
            <div class="zx-pos-card-price" x-text="money(priceCard?.rate ?? priceCard?.price)"></div>
            <div x-show="priceCard && Number(priceCard.discount_percentage) > 0" class="zx-muted" x-text="money(priceCard?.price) + ' − ' + Number(priceCard?.discount_percentage) + '%'"></div>
            <template x-for="free in (priceCard?.free_items || [])"><div class="zx-pos-free" x-text="'+ ' + Number(free.qty) + ' ' + free.item_name + ' (' + cfg.t.free + ')'"></div></template>
            <div class="zx-muted" x-text="cfg.t.stock + ': ' + Number(priceCard?.stock ?? 0)"></div>
        </div>

        {{-- Return --}}
        <div class="zx-pos-row" x-show="mode === 'return' && !returnSale" x-cloak>
            <button type="button" class="zx-pos-btn" @click="noReceipt()" x-text="cfg.t.noReceipt"></button>
        </div>
        <div class="zx-pos-return" x-show="mode === 'return' && returnSale" x-cloak>
            <div class="zx-pos-card-title" x-text="returnSale?.name + ' · ' + (returnSale?.customer || '') + ' · ' + (returnSale?.posting_date || '')"></div>
            <table class="zx-pos-table">
                <tbody>
                <template x-for="line in (returnSale?.lines || [])" :key="line.invoice_detail_id">
                    <tr>
                        <td><span x-text="line.item_name"></span><span class="zx-muted" x-show="line.serials && line.serials.length" x-text="' · ' + (line.serials || []).join(', ')"></span></td>
                        <td class="zx-num" x-text="money(line.rate)"></td>
                        <template x-if="!returnSale.noReceipt"><td class="zx-num zx-muted" x-text="'/ ' + Number(line.returnable)"></td></template>
                        <template x-if="!returnSale.noReceipt"><td class="zx-num"><input type="text" inputmode="decimal" class="zx-pos-qty" x-model="returnQty[line.invoice_detail_id]" :placeholder="cfg.t.returnQty"></td></template>
                        <template x-if="returnSale.noReceipt"><td class="zx-num"><input type="text" inputmode="decimal" class="zx-pos-qty" x-model="line.qty" :readonly="!!line.serials"></td></template>
                    </tr>
                </template>
                </tbody>
            </table>
            <div class="zx-pos-row">
                <label><span x-text="cfg.t.refundWith"></span>
                    <select x-model.number="returnMethod"><template x-for="m in cfg.methods"><option :value="m.id" x-text="m.name"></option></template></select>
                </label>
                <button type="button" class="zx-pos-btn is-primary" @click="refund()" x-text="cfg.t.refund + ' ' + money(returnTotal())"></button>
            </div>
        </div>

        {{-- Cart --}}
        <table class="zx-pos-table zx-pos-cart" x-show="mode !== 'return'">
            <thead><tr><th x-text="cfg.t.item"></th><th class="zx-num" x-text="cfg.t.qty"></th><th class="zx-num" x-text="cfg.t.price"></th><th class="zx-num" x-text="cfg.t.discount"></th><th class="zx-num" x-text="cfg.t.amount"></th><th></th></tr></thead>
            <tbody>
            <template x-for="(line, i) in shownLines()" :key="line.key">
                <tr :class="{ 'is-free': line.free, 'is-last': i === lastIndex }">
                    <td><span x-text="line.name"></span><span x-show="line.free" class="zx-pos-free" x-text="' (' + cfg.t.free + ')'"></span></td>
                    <td class="zx-num">
                        <template x-if="!line.free"><span class="zx-pos-stepper"><button type="button" @click="step(line.index, -1)">−</button><input type="text" inputmode="decimal" class="zx-pos-qty" :value="line.qty" @change="setQty(line.index, $event.target.value)"><button type="button" @click="step(line.index, 1)">+</button></span></template>
                        <template x-if="line.free"><span x-text="Number(line.qty)"></span></template>
                    </td>
                    <td class="zx-num" x-text="money(line.rate)"></td>
                    <td class="zx-num"><template x-if="!line.free"><input type="text" inputmode="decimal" class="zx-pos-qty" :value="line.discount || ''" @change="setDiscount(line.index, $event.target.value)"></template></td>
                    <td class="zx-num" x-text="money(line.amount)"></td>
                    <td><template x-if="!line.free"><button type="button" class="zx-pos-x" :title="cfg.t.remove" @click="remove(line.index)">×</button></template></td>
                </tr>
            </template>
            <tr x-show="!cart.lines.length"><td colspan="6" class="zx-muted zx-pos-empty" x-text="cfg.t.empty"></td></tr>
            </tbody>
        </table>
    </section>

    <aside class="zx-pos-right">
        <div class="zx-pos-customer">
            <button type="button" class="zx-pos-btn" @click="openCustomers()" x-text="cfg.t.customer + ': ' + (cart.customer?.name || cfg.profile.walkInName)"></button>
            <div x-show="customerSearch" x-cloak class="zx-pos-customer-search">
                <input type="text" x-ref="customerInput" x-model="customerQuery" @input.debounce.250ms="findCustomers()" :placeholder="cfg.t.searchCustomer" @keydown.escape.stop="customerSearch = false; focusScan()">
                <ul><template x-for="c in customers" :key="c.id"><li @click="chooseCustomer(c)" x-text="c.name"></li></template></ul>
            </div>
            <div class="zx-pos-row">
                <input type="text" x-model="cart.referral" @change="changed()" :placeholder="cfg.t.referral">
                <input type="text" inputmode="numeric" x-model="cart.points" @change="changed()" :placeholder="cfg.t.points" x-show="quote?.loyalty_balance !== null && quote?.loyalty_balance !== undefined">
            </div>
            <div class="zx-muted" x-show="quote?.loyalty_balance" x-text="quote?.loyalty_balance + ' ' + cfg.t.pointsAvailable"></div>
        </div>

        <dl class="zx-pos-totals">
            <dt x-text="cfg.t.total"></dt><dd x-text="money(quote ? quote.total : localTotal(cart))"></dd>
            <template x-if="quote && Number(quote.referral_discount) > 0"><dt x-text="cfg.t.referral"></dt></template>
            <template x-if="quote && Number(quote.referral_discount) > 0"><dd x-text="'− ' + money(quote.referral_discount)"></dd></template>
            <template x-if="quote && Number(quote.total_taxes) > 0"><dt x-text="cfg.t.taxes"></dt></template>
            <template x-if="quote && Number(quote.total_taxes) > 0"><dd x-text="money(quote.total_taxes)"></dd></template>
            <template x-if="quote && Number(quote.loyalty_amount) > 0"><dt x-text="cfg.t.points"></dt></template>
            <template x-if="quote && Number(quote.loyalty_amount) > 0"><dd x-text="'− ' + money(quote.loyalty_amount)"></dd></template>
            <dt class="zx-pos-due" x-text="cfg.t.toPay"></dt><dd class="zx-pos-due" x-text="money(due()) + ' ' + cfg.currency"></dd>
        </dl>

        {{-- Payment --}}
        <div class="zx-pos-pay" x-show="mode === 'pay'" x-cloak>
            <template x-for="m in cfg.methods" :key="m.id">
                <label class="zx-pos-method"><span x-text="m.name"></span>
                    <input type="text" inputmode="decimal" x-model="amounts[m.id]" @focus="$event.target.select()" @keydown.enter.prevent="complete()">
                </label>
            </template>
            <div class="zx-pos-row zx-pos-quick">
                <template x-for="v in quickCash()"><button type="button" class="zx-pos-btn" @click="setCash(v)" x-text="money(v)"></button></template>
            </div>
            <div class="zx-pos-paid"><span x-text="paid() >= due() ? cfg.t.change : cfg.t.left"></span><strong x-text="money(Math.abs(paid() - due()))"></strong></div>
            <button type="button" class="zx-pos-btn is-primary is-big" :disabled="busy" @click="complete()" x-text="cfg.t.complete"></button>
        </div>

        <div class="zx-pos-actions">
            <button type="button" class="zx-pos-btn is-primary is-big" x-show="mode !== 'pay'" :disabled="!cart.lines.length" @click="startPay()" x-text="cfg.t.pay + ' (F9)'"></button>
            <div class="zx-pos-row">
                <button type="button" class="zx-pos-btn" @click="hold()" x-text="cfg.t.hold + ' (F4)'"></button>
                <button type="button" class="zx-pos-btn" @click="setMode('price')" x-text="cfg.t.priceCheck + ' (F2)'"></button>
                <button type="button" class="zx-pos-btn" @click="setMode('return')" x-text="cfg.t.return + ' (F8)'"></button>
            </div>
            <button type="button" class="zx-pos-btn is-quiet" @click="closeShift()" x-text="cfg.t.closeShift"></button>
            <div class="zx-muted zx-pos-keys" x-text="cfg.t.keys"></div>
        </div>
    </aside>
</div>

{{-- Manager PIN --}}
<div class="zx-pos-modal" x-show="pin.open" x-cloak @keydown.escape.stop="pin.open = false; focusScan()">
    <div class="zx-pos-modal-box">
        <div x-text="cfg.t.pinNeeded"></div>
        <div class="zx-pos-pin-reasons" x-text="pin.reasons"></div>
        <input type="password" inputmode="numeric" autocomplete="one-time-code" x-ref="pinInput" x-model="pin.value" :placeholder="cfg.t.pin" @keydown.enter.prevent="pin.retry()">
        <div class="zx-pos-row">
            <button type="button" class="zx-pos-btn" @click="pin.open = false; focusScan()" x-text="cfg.t.cancel"></button>
            <button type="button" class="zx-pos-btn is-primary" @click="pin.retry()" x-text="cfg.t.approve"></button>
        </div>
    </div>
</div>
<iframe x-ref="printer" class="zx-pos-printer" title="receipt"></iframe>
