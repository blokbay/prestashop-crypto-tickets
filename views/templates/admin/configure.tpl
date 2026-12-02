{**
 * Blokbay Crypto Tickets and Revenue Split for PrestaShop.
 *
 * @author    Blokbay <mail@blokbay.com>
 * @copyright 2026 Blokbay
 * @license   https://opensource.org/licenses/MIT MIT License
 *}
<div class="panel" id="blokbaytickets-shares">
  <h3>{$bbt.t.shares|escape:'html':'UTF-8'}</h3>
  <p>{$bbt.t.intro|escape:'html':'UTF-8'}</p>
  <p class="help-block">{$bbt.t.limits|escape:'html':'UTF-8'}</p>
  <form method="post" action="{$bbt.url|escape:'html':'UTF-8'}" class="form-horizontal">
    <div class="form-group">
      <label class="control-label col-lg-3">{$bbt.t.product_id|escape:'html':'UTF-8'}</label>
      <div class="col-lg-2"><input type="number" min="1" name="id_product" class="form-control" value="{$bbt.editing.id_product|escape:'html':'UTF-8'}" required></div>
    </div>
    <div class="form-group">
      <label class="control-label col-lg-3">{$bbt.t.event|escape:'html':'UTF-8'}</label>
      <div class="col-lg-6"><input type="text" name="event_name" maxlength="80" class="form-control" value="{$bbt.editing.event_name|escape:'html':'UTF-8'}"><p class="help-block">{$bbt.t.event_help|escape:'html':'UTF-8'}</p></div>
    </div>
    <table class="table">
      <thead><tr><th></th><th>{$bbt.t.name|escape:'html':'UTF-8'}</th><th>{$bbt.t.wallet|escape:'html':'UTF-8'}</th><th>{$bbt.t.share|escape:'html':'UTF-8'}</th></tr></thead>
      <tbody>
        <tr>
          <td>{$bbt.t.organizer|escape:'html':'UTF-8'}</td>
          <td><input type="text" name="organizer_name" maxlength="80" class="form-control" value="{$bbt.editing.organizer_name|escape:'html':'UTF-8'}"></td>
          <td><input type="text" name="organizer_wallet" class="form-control" placeholder="{$bbt.t.empty_main|escape:'html':'UTF-8'}" value="{$bbt.editing.organizer_wallet|escape:'html':'UTF-8'}"></td>
          <td></td>
        </tr>
        {foreach from=$bbt.partners item=p}
          <tr>
            <td>{$p.label|escape:'html':'UTF-8'}</td>
            <td><input type="text" name="p{$p.i|intval}_name" maxlength="80" class="form-control" value="{$p.name|escape:'html':'UTF-8'}"></td>
            <td><input type="text" name="p{$p.i|intval}_wallet" class="form-control" value="{$p.wallet|escape:'html':'UTF-8'}"></td>
            <td><input type="text" name="p{$p.i|intval}_share" inputmode="decimal" class="form-control fixed-width-sm" value="{$p.share|escape:'html':'UTF-8'}"></td>
          </tr>
        {/foreach}
      </tbody>
    </table>
    <button type="submit" name="submitBlokbayticketsEvent" value="1" class="btn btn-primary">{$bbt.t.save|escape:'html':'UTF-8'}</button>
  </form>
</div>

<div class="panel" id="blokbaytickets-events">
  <h3>{$bbt.t.events|escape:'html':'UTF-8'}</h3>
  {if !$bbt.events}
    <p>{$bbt.t.none_events|escape:'html':'UTF-8'}</p>
  {else}
    <table class="table">
      <thead><tr><th>{$bbt.t.product_id|escape:'html':'UTF-8'}</th><th>{$bbt.t.product|escape:'html':'UTF-8'}</th><th>{$bbt.t.event|escape:'html':'UTF-8'}</th><th>{$bbt.t.events|escape:'html':'UTF-8'}</th><th></th></tr></thead>
      <tbody>
        {foreach from=$bbt.events item=e}
          <tr>
            <td>{$e.id_product|intval}</td><td>{$e.product|escape:'html':'UTF-8'}</td><td>{$e.event|escape:'html':'UTF-8'}</td><td>{$e.shares|escape:'html':'UTF-8'}</td>
            <td>
              <a class="btn btn-default btn-xs" href="{$bbt.url|escape:'html':'UTF-8'}&amp;edit_product={$e.id_product|intval}">{$bbt.t.edit|escape:'html':'UTF-8'}</a>
              <form method="post" action="{$bbt.url|escape:'html':'UTF-8'}" style="display:inline"><input type="hidden" name="id_product" value="{$e.id_product|intval}"><button type="submit" name="deleteBlokbayticketsEvent" value="1" class="btn btn-default btn-xs">{$bbt.t.remove|escape:'html':'UTF-8'}</button></form>
            </td>
          </tr>
        {/foreach}
      </tbody>
    </table>
  {/if}
</div>

<div class="panel" id="blokbaytickets-summary">
  <h3>{$bbt.t.summary|escape:'html':'UTF-8'}</h3>
  <p class="help-block">{$bbt.t.summary_help|escape:'html':'UTF-8'}</p>
  <form method="get" action="{$bbt.url|escape:'html':'UTF-8'}" class="form-inline" onsubmit="window.location='{$bbt.url|escape:'javascript':'UTF-8'}&bbt_period='+this.bbt_period.value; return false;">
    <label>{$bbt.t.period|escape:'html':'UTF-8'}
      <select name="bbt_period" class="form-control">
        {foreach from=$bbt.periods key=k item=v}<option value="{$k|escape:'html':'UTF-8'}"{if $k == $bbt.period} selected{/if}>{$v|escape:'html':'UTF-8'}</option>{/foreach}
      </select>
    </label>
    <button type="submit" class="btn btn-default">{$bbt.t.show|escape:'html':'UTF-8'}</button>
  </form>
  {if $bbt.capped}<p class="alert alert-warning">{$bbt.capped|escape:'html':'UTF-8'}</p>{/if}
  {if !$bbt.report}
    <p>{$bbt.t.none|escape:'html':'UTF-8'}</p>
  {else}
    <table class="table">
      <thead><tr><th>{$bbt.t.event|escape:'html':'UTF-8'}</th><th>{$bbt.t.tickets|escape:'html':'UTF-8'}</th><th>{$bbt.t.orders|escape:'html':'UTF-8'}</th><th>{$bbt.t.revenue|escape:'html':'UTF-8'}</th><th>{$bbt.t.events|escape:'html':'UTF-8'}</th></tr></thead>
      <tbody>
        {foreach from=$bbt.report item=r}
          <tr class="blokbaytickets-event"><td>{$r.event|escape:'html':'UTF-8'}</td><td>{$r.qty|intval}</td><td>{$r.orders|intval}</td><td>{$r.revenue|escape:'html':'UTF-8'}</td><td>{foreach from=$r.parts item=p}{$p|escape:'html':'UTF-8'}<br>{/foreach}</td></tr>
        {/foreach}
      </tbody>
    </table>
  {/if}
</div>
