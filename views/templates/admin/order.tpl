{**
 * Blokbay Crypto Tickets and Revenue Split for PrestaShop.
 *
 * @author    Blokbay <mail@blokbay.com>
 * @copyright 2026 Blokbay
 * @license   https://opensource.org/licenses/MIT MIT License
 *}
<div class="card panel mt-2" id="blokbaytickets-order">
  <div class="card-header panel-heading"><h3 class="card-header-title">{$bbt.heading|escape:'html':'UTF-8'}</h3></div>
  <div class="card-body">
    <p>{$bbt.title|escape:'html':'UTF-8'}</p>
    {if $bbt.parts}
      <table class="table">
        <thead><tr><th>{$bbt.recipient|escape:'html':'UTF-8'}</th><th>{$bbt.wallet|escape:'html':'UTF-8'}</th><th>{$bbt.amount|escape:'html':'UTF-8'}</th></tr></thead>
        <tbody>
          {foreach from=$bbt.parts item=p}
            <tr><td>{$p.name|escape:'html':'UTF-8'}</td><td><code>{$p.wallet|escape:'html':'UTF-8'}</code></td><td>{$p.amount|escape:'html':'UTF-8'}</td></tr>
          {/foreach}
        </tbody>
      </table>
    {/if}
  </div>
</div>
