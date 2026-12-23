<?php

declare(strict_types=1);

namespace App\Interactive;

use App\Exception\LearningContentException;
use App\LearningContent\Content\LearningContentDocument;

/**
 * Builds the sandboxed engine page. Game JSON and simulation tasks are injected server-side.
 */
final class InteractivePlayRenderer
{
    public function __construct(
        private readonly InteractiveEngineCatalog $engines,
    ) {
    }

    public function render(LearningContentDocument $document, ?int $grade = null): string
    {
        if (!$document->isInteractive() || null === $document->engine) {
            throw LearningContentException::contentInvalid('Interactive document required.');
        }
        $html = $this->engines->read($document->engine);
        if (str_starts_with($document->engine, 'game:')) {
            return $this->injectGameData($html, $document->interactivePayload ?? []);
        }

        $task = $document->interactivePayload;
        if (null === $task) {
            return $html;
        }
        if (null !== $grade && !isset($task['g'])) {
            $task['g'] = $grade;
        }

        return $this->injectSimulationTask($html, $task);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function injectGameData(string $html, array $data): string
    {
        $json = $this->encode($data);
        $pattern = '/<script type="application\/json" id="testlig-game-data">(.*?)<\/script>/s';
        if (1 !== preg_match_all($pattern, $html, $matches, \PREG_OFFSET_CAPTURE) || [] === $matches[0]) {
            throw LearningContentException::contentInvalid('Game engine is missing its data slot.');
        }
        $last = $matches[0][array_key_last($matches[0])];
        $replacement = '<script type="application/json" id="testlig-game-data">'."\n".$json."\n".'</script>';

        return substr($html, 0, $last[1]).$replacement.substr($html, $last[1] + \strlen($last[0]));
    }

    /**
     * @param array<string, mixed> $task
     */
    private function injectSimulationTask(string $html, array $task): string
    {
        $payload = $this->encode($task);
        $loader = str_replace('__TASK__', $payload, self::SIM_TASK_LOADER);
        if (!str_contains($html, '</body>')) {
            throw LearningContentException::contentInvalid('Simulation engine is missing a body.');
        }

        return str_replace('</body>', $loader."\n</body>", $html);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encode(array $payload): string
    {
        $json = json_encode($payload, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        return str_replace('</', '<\/', $json);
    }

    /**
     * Task fields: title, q, a, h, note, set, click, hide, and optional steps.
     * A steps list replaces q/a/h with one question per step; the steps open in order
     * and the result is posted only after the last step is answered correctly.
     */
    private const SIM_TASK_LOADER = <<<'HTML'
<style>.tl-task{background:#fff;border:2px solid #F97316;border-radius:16px;padding:12px 14px;margin:0 0 12px;font-weight:800;line-height:1.5}.tl-task p{margin:4px 0}.tl-task .r{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.tl-task input{font:inherit;font-weight:900;padding:8px 10px;border:2px solid #E3E8F2;border-radius:10px;width:140px}.tl-task button{font:inherit;font-weight:800;border-radius:12px;padding:9px 14px;cursor:pointer;background:#F97316;color:#fff;border:0}.tl-task .ok{color:#087F5B}.tl-task .no{color:#E03131}.tl-task small{color:#5B6585;font-weight:700}</style>
<script>(function(){var c=__TASK__;
function N(s){return String(s).toLocaleLowerCase('tr').replace(/\s+/g,'').replace(/,/g,'.').replace(/−/g,'-').replace(/[°%]/g,'').replace(/(cm³|cm²|cm|km|kg|g|n|tl|dk|birim|°c|c|m)$/,'');}
function list(v){return Array.isArray(v)?v:[];}
var S=list(c.steps).filter(function(x){return x&&x.q&&list(x.a).length;});if(!S.length)S=[{q:c.q||'',a:list(c.a),h:c.h||null}];
function go(){var h=document.querySelector('h1'),sb=document.querySelector('.sub');if(c.title&&h){h.textContent=c.title;document.title=c.title+' — Testlig';}if(sb)sb.textContent=(c.g||'')+'. sınıf · Simülasyon görevi';
Object.keys(c.set||{}).forEach(function(id){var e=document.getElementById(id);if(!e)return;var o=c.set[id];if(typeof o!=='object'||o===null)o={value:o};['min','max','step'].forEach(function(a){if(o[a]!=null)e[a]=o[a];});if(o.value!=null)e.value=o.value;e.dispatchEvent(new Event('input',{bubbles:true}));e.dispatchEvent(new Event('change',{bubbles:true}));});
list(c.click).forEach(function(s){var e=document.querySelector(s);if(e)e.click();});var HID=[];list(c.hide).forEach(function(s){document.querySelectorAll(s).forEach(function(e){e.style.visibility='hidden';HID.push(e);});});
var anyHint=S.some(function(x){return x.h;});
var b=document.createElement('div');b.className='tl-task';b.innerHTML='<div>Görev</div><p id="tl-q"></p><div class="r"><input id="tl-a" aria-label="Cevabın" placeholder="Cevabın"><button id="tl-c" type="button">Kontrol et</button>'+(anyHint?'<button id="tl-h" type="button" style="background:#fff;color:#16203F;border:2px solid #E3E8F2">İpucu</button>':'')+'</div><p id="tl-r" aria-live="polite"></p>';
if(sb&&sb.parentNode)sb.parentNode.insertBefore(b,sb.nextSibling);else document.body.insertBefore(b,document.body.firstChild);
var r=b.querySelector('#tl-r'),qn=b.querySelector('#tl-q'),inp=b.querySelector('#tl-a'),hb=b.querySelector('#tl-h'),si=0,done=false;
function show(){qn.textContent=(S.length>1?'Adım '+(si+1)+'/'+S.length+' · ':'')+S[si].q;inp.value='';if(hb)hb.style.display=S[si].h?'':'none';}show();
function chk(){if(done)return;var v=N(inp.value);if(!v){r.className='';r.textContent='Önce cevabını yaz.';return;}var ok=list(S[si].a).some(function(x){return N(x)===v;});var last=si>=S.length-1;r.className=ok?'ok':'no';
if(!ok){r.textContent='Tekrar dene. Simülasyonu kullanarak kontrol edebilirsin.';try{parent.postMessage({type:'testlig:game-result',game:'sim:'+(c.key||''),score:0},'*');}catch(e){}return;}
if(!last){r.textContent='Doğru! Sonraki adım geliyor…';setTimeout(function(){si++;show();r.className='';r.textContent='';inp.focus();},900);return;}
done=true;HID.forEach(function(e){e.style.visibility='';});r.textContent=(S.length>1?'Görev tamam! ':'Doğru! ')+(c.note||'');try{parent.postMessage({type:'testlig:game-result',game:'sim:'+(c.key||''),score:1},'*');}catch(e){}}
b.querySelector('#tl-c').onclick=chk;inp.onkeydown=function(e){if(e.key==='Enter')chk();};if(hb)hb.onclick=function(){r.className='';r.textContent='İpucu: '+(S[si].h||'');};}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',function(){setTimeout(go,50);});else setTimeout(go,50);})();</script>
HTML;
}
