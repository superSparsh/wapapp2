@props([
    'type' => 'chatbot', // chatbot | drip | flow
])

@php
  $allowed = \App\Domains\Automation\Support\AutomationAiCreateGate::allows();
  $type = in_array($type, ['chatbot', 'drip', 'flow'], true) ? $type : 'chatbot';
  $label = match ($type) {
      'drip' => 'drip campaign',
      'flow' => 'WhatsApp flow',
      default => 'chatbot',
  };
@endphp

@if ($allowed)
  <button
    type="button"
    data-automation-ai-open
    data-automation-ai-type="{{ $type }}"
    class="fd-btn inline-flex items-center justify-center gap-2 rounded border border-green-500 bg-green-50 px-4 py-3 text-sm font-semibold leading-[1.5] text-green-600 transition-colors hover:bg-green-100"
  >
    Create with AI
  </button>

  @once
    <dialog
      id="automation-ai-create-modal"
      class="w-[min(560px,calc(100vw-2rem))] rounded-2xl border border-border bg-elevated p-0 text-text-primary shadow-xl backdrop:bg-black/40"
    >
      <form method="dialog" class="flex items-start justify-between gap-3 border-b border-border px-5 py-4">
        <div>
          <h2 class="text-lg font-semibold" data-automation-ai-title>Create with AI</h2>
          <p class="mt-1 text-sm text-text-subtle">Describe what you need. We will draft it with Tittu Gateway and open the editor.</p>
        </div>
        <button type="submit" class="rounded-lg px-2 py-1 text-lg leading-none text-text-subtle hover:bg-surface" aria-label="Close">&times;</button>
      </form>

      <div class="space-y-4 px-5 py-4">
        <label class="flex flex-col gap-1.5 text-sm">
          <span class="font-semibold">Your prompt</span>
          <textarea
            id="automation-ai-prompt"
            rows="5"
            maxlength="2000"
            class="rounded-xl border border-border bg-surface px-3 py-2 text-sm outline-none focus:border-green-500"
            placeholder="Example: Welcome new leads, ask their city, then share pricing and hand off to a human."
          ></textarea>
        </label>
        <p id="automation-ai-error" class="hidden text-sm font-medium text-red-600"></p>
        <p id="automation-ai-status" class="hidden text-sm text-text-subtle"></p>
      </div>

      <div class="flex justify-end gap-2 border-t border-border px-5 py-4">
        <button type="button" data-automation-ai-cancel class="rounded-lg border border-border px-4 py-2 text-sm font-semibold">Cancel</button>
        <button type="button" data-automation-ai-submit class="rounded-lg bg-green-500 px-4 py-2 text-sm font-semibold text-white hover:bg-green-600">
          Generate draft
        </button>
      </div>
    </dialog>

    <script>
      (function () {
        if (window.__automationAiCreateBound) return;
        window.__automationAiCreateBound = true;

        var modal = document.getElementById('automation-ai-create-modal');
        var promptEl = document.getElementById('automation-ai-prompt');
        var errorEl = document.getElementById('automation-ai-error');
        var statusEl = document.getElementById('automation-ai-status');
        var titleEl = modal ? modal.querySelector('[data-automation-ai-title]') : null;
        var activeType = 'chatbot';
        var submitting = false;
        var endpoint = @json(route('automation.ai-create'));

        function csrfToken() {
          var meta = document.querySelector('meta[name="csrf-token"]');
          return meta ? meta.getAttribute('content') : '';
        }

        function setError(message) {
          if (!errorEl) return;
          if (!message) {
            errorEl.classList.add('hidden');
            errorEl.textContent = '';
            return;
          }
          errorEl.textContent = message;
          errorEl.classList.remove('hidden');
        }

        function setStatus(message) {
          if (!statusEl) return;
          if (!message) {
            statusEl.classList.add('hidden');
            statusEl.textContent = '';
            return;
          }
          statusEl.textContent = message;
          statusEl.classList.remove('hidden');
        }

        function openFor(type) {
          activeType = type || 'chatbot';
          var label = activeType === 'drip' ? 'drip campaign' : (activeType === 'flow' ? 'WhatsApp flow' : 'chatbot');
          if (titleEl) titleEl.textContent = 'Create ' + label + ' with AI';
          if (promptEl) promptEl.value = '';
          setError('');
          setStatus('');
          if (modal && typeof modal.showModal === 'function') {
            modal.showModal();
          }
        }

        document.addEventListener('click', function (event) {
          var openBtn = event.target.closest('[data-automation-ai-open]');
          if (openBtn) {
            openFor(openBtn.getAttribute('data-automation-ai-type') || 'chatbot');
            return;
          }

          if (event.target.closest('[data-automation-ai-cancel]')) {
            if (modal) modal.close();
            return;
          }

          if (!event.target.closest('[data-automation-ai-submit]')) return;
          if (submitting) return;

          var prompt = promptEl ? promptEl.value.trim() : '';
          if (prompt.length < 8) {
            setError('Please write a short description (at least 8 characters).');
            return;
          }

          submitting = true;
          setError('');
          setStatus('Generating with Tittu Gateway…');

          fetch(endpoint, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-CSRF-TOKEN': csrfToken(),
              'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({ type: activeType, prompt: prompt })
          })
            .then(function (response) {
              return response.json().then(function (payload) {
                return { ok: response.ok, status: response.status, payload: payload || {} };
              }).catch(function () {
                return { ok: response.ok, status: response.status, payload: {} };
              });
            })
            .then(function (result) {
              if (!result.ok) {
                var msg = result.payload.message
                  || (result.payload.errors && result.payload.errors.prompt && result.payload.errors.prompt[0])
                  || 'Unable to create with AI.';
                setError(msg);
                setStatus('');
                return;
              }

              var editUrl = result.payload.result && result.payload.result.edit_url;
              setStatus(result.payload.message || 'Draft ready. Opening editor…');
              if (editUrl) {
                window.location.href = editUrl;
              }
            })
            .catch(function () {
              setError('Network error. Please try again.');
              setStatus('');
            })
            .finally(function () {
              submitting = false;
            });
        });
      })();
    </script>
  @endonce
@endif
