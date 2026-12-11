const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../assets/stock-autocreate.js'), 'utf8');

function input(value, attrs = {}) {
  const values = new Map(Object.entries(attrs));
  return {value, getAttribute:k=>values.get(k) ?? null, setAttribute:(k,v)=>values.set(k,String(v)),
    matches:s=>s==='input[data-field="stock"]', dispatchEvent:()=>{}};
}
function label() {
  const classes = new Set(['test-fieldmsg']);
  classes.remove = k=>classes.delete(k);
  return {textContent:'', classList:classes};
}
async function run({price, failPrice=false, priceEdit=null, zero=false, retry=false}) {
  const stock = input('0',{'data-saved':'0'});
  const priceInput = input(price,{'data-saved':''});
  const priceMessage = label(), stockMessage = label();
  const attributes = new Map(Object.entries({'data-key':'card|normal|EN','data-card':'card','data-finish':'normal','data-post':'','data-status':'none'}));
  const row = {isConnected:true, getAttribute:k=>attributes.get(k) ?? null, setAttribute:(k,v)=>attributes.set(k,String(v)),removeAttribute:k=>attributes.delete(k),
    querySelector:s=>({
      'input[data-field="stock"]':stock, 'input[data-field="price"]':priceInput,
      'span[data-msg="price"]':priceMessage, 'span[data-msg="stock"]':stockMessage
    }[s] ?? null)};
  stock.closest = ()=>row;
  const btn = {getAttribute:()=>'+1',closest:s=>s.startsWith('button')?btn:row};
  const calls = [], handlers = {};
  let dispatched = 0;
  priceInput.dispatchEvent = ()=>{dispatched++;};
  class FakeFormData { constructor(){this.data={};} append(k,v){this.data[k]=String(v);} }
  class FakeEvent {constructor(type){this.type=type;}}
  const context = {
    NPS_STOCK_AUTOCREATE:{ajaxUrl:'test',nonce:'nonce',createAction:'create',setStockAction:'stock',setPriceAction:'price',deleteAction:'delete',setIdSelector:'#set'},
    document:{activeElement:null,querySelector:()=>({value:'set'}),addEventListener:(type,fn)=>{handlers[type]=fn;}},
    FormData:FakeFormData,Event:FakeEvent,setTimeout:()=>{},
    fetch:async(_,opts)=>{
      const data=opts.body.data;calls.push(data);
      if(data.action==='create')return {json:async()=>({success:true,data:{post_id:42}})};
      if(data.action==='price'){
        // Other handlers must still see an uncreated row while the initial
        // price save is pending. Simulate a later user edit if requested.
        assert.equal(row.getAttribute('data-post'),'');
        if(priceEdit!==null)priceInput.value=priceEdit;
        if(failPrice)return {json:async()=>({success:false,data:{message:'Prisfejl'}})};
        return {json:async()=>({success:true,data:{price:Number(data.price.replace(',','.'))}})};
      }
      if(data.action==='stock')return {json:async()=>({success:true,data:{stock:Number(data.stock)}})};
      if(data.action==='delete')return {json:async()=>({success:true,data:{deleted:true}})};
      throw new Error('Unexpected request '+data.action);
    }
  };
  vm.runInNewContext(source,context);
  handlers.click({target:btn,preventDefault(){},stopImmediatePropagation(){}});
  // Flush the actual asynchronous per-row queue.
  for(let i=0;i<20;i++) await new Promise(resolve=>setImmediate(resolve));
  assert.equal(row.getAttribute('data-post'),'42');
  assert.equal(stock.getAttribute('data-saved'),'1');
  if (retry) {
    handlers.click({target:btn,preventDefault(){},stopImmediatePropagation(){}});
    for(let i=0;i<20;i++) await new Promise(resolve=>setImmediate(resolve));
    assert.equal(calls.filter(c=>c.action==='create').length,1);
  }
  return {calls,priceInput,priceMessage,row,dispatched};
}

(async()=>{
  let r=await run({price:'12.50'});
  assert.deepEqual(r.calls.map(c=>c.action),['create','price','stock']);
  assert.equal(r.calls[1].postId,'42');
  assert.equal(r.calls[1].price,'12.50');
  assert.equal(r.priceInput.getAttribute('data-saved'),'12.5');
  assert.equal(r.row.getAttribute('data-price'),'12.5');
  assert.equal(r.priceInput.value,'12.5');
  r=await run({price:''});
  assert.deepEqual(r.calls.map(c=>c.action),['create','stock']);
  r=await run({price:'0'});
  assert.equal(r.calls[1].price,'0');
  assert.equal(r.priceInput.getAttribute('data-saved'),'0');
  r=await run({price:'12.50',failPrice:true,retry:true});
  assert.deepEqual(r.calls.map(c=>c.action),['create','price','stock','stock']);
  assert.equal(r.priceInput.value,'12.50');
  assert.equal(r.priceInput.getAttribute('data-saved'),'');
  assert.match(r.priceMessage.textContent,/gem prisen igen/);
  r=await run({price:'12.50',priceEdit:'18'});
  assert.equal(r.priceInput.value,'18');
  assert.equal(r.priceInput.getAttribute('data-saved'),'12.5');
  assert.equal(r.dispatched,1);
  console.log('Stock autocreate staged-price regression tests passed.');
})().catch(err=>{console.error(err);process.exitCode=1;});
