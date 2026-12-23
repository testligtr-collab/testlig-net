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

    private const SIM_TASK_LOADER = <<<'HTML'
<style>.tl-task{background:#fff;border:2px solid #F97316;border-radius:16px;padding:12px 14px;margin:0 0 12px;font-weight:800;line-height:1.5}.tl-task p{margin:4px 0}.tl-task .r{display:flex;gap:8px;flex-wrap:wrap;align-items:center}.tl-task input{font:inherit;font-weight:900;padding:8px 10px;border:2px solid #E3E8F2;border-radius:10px;width:140px}.tl-task button{font:inherit;font-weight:800;border-radius:12px;padding:9px 14px;cursor:pointer;background:#F97316;color:#fff;border:0}.tl-task .ok{color:#087F5B}.tl-task .no{color:#E03131}.tl-task small{color:#5B6585;font-weight:700}</style>
<script>(function(){var c=__TASK__;
function N(s){return String(s).toLocaleLowerCase('tr').replace(/\s+/g,'').replace(/,/g,'.').replace(/−/g,'-').replace(/[°%]/g,'').replace(/(cm³|cm²|cm|km|kg|g|n|tl|dk|birim|°c|c|m)$/,'');}
function go(){var h=document.querySelector('h1'),sb=document.querySelector('.sub');if(c.title&&h){h.textContent=c.title;document.title=c.title+' — Testlig';}if(sb)sb.textContent=(c.g||'')+'. sınıf · Simülasyon görevi';
Object.keys(c.set||{}).forEach(function(id){var e=document.getElementById(id);if(!e)return;var o=c.set[id];if(typeof o!=='object')o={value:o};['min','max','step'].forEach(function(a){if(o[a]!=null)e[a]=o[a];});if(o.value!=null)e.value=o.value;e.dispatchEvent(new Event('input',{bubbles:true}));e.dispatchEvent(new Event('change',{bubbles:true}));});
(c.click||[]).forEach(function(s){var e=document.querySelector(s);if(e)e.click();});var HID=[];(c.hide||[]).forEach(function(s){document.querySelectorAll(s).forEach(function(e){e.style.visibility='hidden';HID.push(e);});});
var b=document.createElement('div');b.className='tl-task';b.innerHTML='<div>Görev</div><p></p><div class="r"><input id="tl-a" aria-label="Cevabın" placeholder="Cevabın"><button id="tl-c" type="button">Kontrol et</button>'+(c.h?'<button id="tl-h" type="button" style="background:#fff;color:#16203F;border:2px solid #E3E8F2">İpucu</button>':'')+'</div><p id="tl-r" aria-live="polite"></p>';
b.querySelector('p').textContent=c.q||'';if(sb&&sb.parentNode)sb.parentNode.insertBefore(b,sb.nextSibling);var r=b.querySelector('#tl-r');
function chk(){var v=N(b.querySelector('#tl-a').value);if(!v){r.className='';r.textContent='Önce cevabını yaz.';return;}var ok=(c.a||[]).some(function(x){return N(x)===v;});r.className=ok?'ok':'no';if(ok)HID.forEach(function(e){e.style.visibility='';});r.textContent=ok?'Doğru! '+(c.note||''):'Tekrar dene. Simülasyonu kullanarak kontrol edebilirsin.';try{parent.postMessage({type:'testlig:game-result',game:'sim:'+(c.key||''),score:ok?1:0},'*');}catch(e){}}
b.querySelector('#tl-c').onclick=chk;b.querySelector('#tl-a').onkeydown=function(e){if(e.key==='Enter')chk();};if(c.h)b.querySelector('#tl-h').onclick=function(){r.className='';r.textContent='İpucu: '+c.h;};}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',function(){setTimeout(go,50);});else setTimeout(go,50);})();</script>
HTML;
}
