@props([
    'type' => 'chatbot', // chatbot | drip | flow
])

@php
  $allowed = \App\Domains\Automation\Support\AutomationAiCreateGate::allows();
  $type = in_array($type, ['chatbot', 'drip', 'flow'], true) ? $type : 'chatbot';
  $copy = match ($type) {
      'drip' => [
          'title' => 'Create drip campaign with AI',
          'subtitle' => 'Describe your drip sequence in English. We will draft timed messages and open the designer.',
          'placeholder' => 'Example: Welcome new subscribers, wait 1 day, send a product tip, wait 2 days, then send a soft offer to book a demo.',
          'label' => 'drip campaign',
      ],
      'flow' => [
          'title' => 'Create WhatsApp Flow with AI',
          'subtitle' => 'Describe the form in English. We will draft screens and open the flow editor.',
          'placeholder' => 'Example: Lead form for a coaching business. Ask interest, then collect name, email, and phone, then a thank-you confirmation screen.',
          'label' => 'WhatsApp flow',
      ],
      default => [
          'title' => 'Create chatbot with AI',
          'subtitle' => 'Describe your chatbot in English. We will draft the conversation flow and open the editor.',
          'placeholder' => 'Example: I run a dental clinic in Pune. Welcome new patients, show buttons for Appointment, Pricing, and Emergency, ask for name and preferred time, then confirm that a teammate will call back.',
          'label' => 'chatbot',
      ],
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
    <div
      id="automation-ai-create-modal"
      class="fixed inset-0 z-50 hidden items-center justify-center bg-overlay px-4 py-12 sm:px-6 sm:py-16"
      role="dialog"
      aria-modal="true"
      aria-labelledby="automation-ai-create-title"
      data-modal
    >
      <div class="relative flex max-h-full w-full max-w-4xl flex-col overflow-hidden rounded-2xl bg-elevated px-5 py-7 pb-[max(1.75rem,env(safe-area-inset-bottom))] shadow-xl sm:px-8 sm:py-8">
        <div class="mx-auto mb-3 h-1 w-10 rounded-full bg-border sm:hidden" aria-hidden="true"></div>
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0">
            <h3 id="automation-ai-create-title" class="text-lg font-semibold text-text-primary" data-automation-ai-title>
              Create with AI
            </h3>
            <p class="mt-1 text-sm text-text-muted" data-automation-ai-subtitle>Describe what you need in English.</p>
          </div>
          <button
            type="button"
            data-automation-ai-cancel
            class="flex size-9 shrink-0 items-center justify-center rounded-lg text-xl text-text-muted hover:bg-muted-surface hover:text-text-body"
            aria-label="Close"
          >&times;</button>
        </div>

        <div class="mt-4 flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto">
          <div class="flex flex-col gap-1.5">
            <label for="automation-ai-prompt" class="text-sm font-semibold text-text-body">Your prompt (English)</label>
            <textarea
              id="automation-ai-prompt"
              rows="10"
              maxlength="3500"
              class="min-h-[220px] w-full rounded-lg border border-divider bg-surface px-4 py-3 text-sm leading-6 text-text-body outline-none focus:border-green-500"
              placeholder="Describe what you want to create..."
              data-automation-ai-placeholder
            ></textarea>
            <p id="automation-ai-wordcount" class="text-xs text-text-muted">0 / 400 words</p>
          </div>
          <div class="flex flex-col gap-2">
            <p class="text-sm font-semibold text-text-body">Try an example</p>
            <div class="flex flex-col gap-2" data-automation-ai-examples></div>
          </div>
        </div>

        <div class="mt-4 shrink-0 border-t border-divider pt-4">
          <p id="automation-ai-error" class="mb-3 hidden rounded-lg bg-red-50 px-4 py-3 text-sm font-medium text-red-700"></p>
          <p id="automation-ai-status" class="mb-3 hidden text-sm text-text-muted"></p>
          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-xs leading-5 text-text-muted">Generate draft saves this prompt and opens the editor.</p>
            <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end sm:gap-3">
              <button
                type="button"
                data-automation-ai-cancel
                class="min-h-11 rounded-lg border border-divider bg-surface px-5 py-2.5 text-sm font-semibold text-text-body"
              >
                Cancel
              </button>
              <button
                type="button"
                data-automation-ai-submit
                class="min-h-11 rounded-lg bg-green-500 px-5 py-2.5 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-60"
              >
                Generate draft
              </button>
            </div>
          </div>
        </div>

        <div
          id="automation-ai-loader"
          class="absolute inset-0 z-20 hidden flex-col items-center justify-center gap-3 rounded-t-[20px] bg-elevated/90 px-6 text-center sm:rounded-xl"
          aria-live="polite"
          aria-busy="true"
        >
          <span class="inline-block size-9 animate-spin rounded-full border-2 border-green-500 border-t-transparent" aria-hidden="true"></span>
          <p class="text-sm font-semibold text-text-primary">Generating draft…</p>
          <p class="text-xs text-text-muted">Please wait. Don’t click anything else.</p>
        </div>
      </div>
    </div>

    <script>
      (function () {
        if (window.__automationAiCreateBound) return;
        window.__automationAiCreateBound = true;

        var modal = document.getElementById('automation-ai-create-modal');
        var promptEl = document.getElementById('automation-ai-prompt');
        var errorEl = document.getElementById('automation-ai-error');
        var statusEl = document.getElementById('automation-ai-status');
        var loaderEl = document.getElementById('automation-ai-loader');
        var wordCountEl = document.getElementById('automation-ai-wordcount');
        var titleEl = modal ? modal.querySelector('[data-automation-ai-title]') : null;
        var subtitleEl = modal ? modal.querySelector('[data-automation-ai-subtitle]') : null;
        var submitBtn = modal ? modal.querySelector('[data-automation-ai-submit]') : null;
        var cancelBtns = modal ? modal.querySelectorAll('[data-automation-ai-cancel]') : [];
        var activeType = 'chatbot';
        var submitting = false;
        var maxWords = 400;
        var endpoint = @json(route('automation.ai-create'));
        var examplesEl = modal ? modal.querySelector('[data-automation-ai-examples]') : null;
        var copyByType = {
          chatbot: {
            title: 'Create chatbot with AI',
            subtitle: 'Describe your chatbot in English. We will draft the conversation flow and open the editor.',
            placeholder: 'Example: I run a dental clinic in Pune. Welcome new patients, show buttons for Appointment, Pricing, and Emergency, ask for name and preferred time, then confirm that a teammate will call back.',
            examples: [
              {
                label: 'Dental clinic welcome bot',
                prompt: 'I run a dental clinic in Pune. Welcome new patients, show buttons for Appointment, Pricing, and Emergency, ask for name and preferred time, then confirm that a teammate will call back.'
              },
              {
                label: 'Restaurant order helper',
                prompt: 'Create a restaurant chatbot. Greet the customer, offer buttons for Today menu, Book a table, and Talk to staff. For booking, ask date, time, and number of guests, then confirm the request.'
              },
              {
                label: 'Real estate lead qualifier',
                prompt: 'Build a real estate chatbot. Ask whether the customer wants to buy or rent, then ask budget and preferred location, collect name and phone, and say an agent will share matching properties.'
              }
            ]
          },
          drip: {
            title: 'Create drip campaign with AI',
            subtitle: 'Describe your drip sequence in English. We will draft timed messages and open the designer.',
            placeholder: 'Example: Welcome new subscribers, wait 1 day, send a product tip, wait 2 days, then send a soft offer to book a demo.',
            examples: [
              {
                label: 'New subscriber welcome series',
                prompt: 'Welcome new subscribers, wait 1 day, send a product tip, wait 2 days, then send a soft offer to book a demo.'
              },
              {
                label: 'Abandoned enquiry follow-up',
                prompt: 'When someone asks about pricing and does not reply, send a reminder after 1 day, a short case study after 3 days, and a final offer to schedule a call after 7 days.'
              },
              {
                label: 'Post-purchase care sequence',
                prompt: 'After a purchase, send a thank-you message immediately, a usage tip after 2 days, and a feedback request after 7 days.'
              }
            ]
          },
          flow: {
            title: 'Create WhatsApp Flow with AI',
            subtitle: 'Describe the form in English. We will draft screens and open the flow editor.',
            placeholder: 'Example: Lead form for a coaching business. Ask interest, then collect name, email, and phone, then a thank-you confirmation screen.',
            examples: [
              {
                label: 'Coaching lead form',
                prompt: 'Lead form for a coaching business. Ask interest, then collect name, email, and phone, then a thank-you confirmation screen.'
              },
              {
                label: 'Appointment request form',
                prompt: 'Appointment request flow. First screen asks service type, second screen collects preferred date and time, third screen collects name and phone, last screen confirms the request.'
              },
              {
                label: 'Feedback survey',
                prompt: 'Customer feedback flow. Ask overall rating, then what went well, then what can improve, then thank the customer for the feedback.'
              }
            ]
          }
        };

        function renderExamples(type) {
          if (!examplesEl) return;
          var copy = copyByType[type] || copyByType.chatbot;
          var examples = copy.examples || [];
          examplesEl.innerHTML = '';
          examples.forEach(function (example) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'rounded-lg border border-divider bg-surface px-3 py-2.5 text-left text-sm text-text-body transition-colors hover:border-green-500 hover:bg-green-50';
            button.setAttribute('data-automation-ai-example', example.prompt);
            var title = document.createElement('span');
            title.className = 'block font-semibold text-text-primary';
            title.textContent = example.label;
            var body = document.createElement('span');
            body.className = 'mt-0.5 block text-xs leading-5 text-text-muted';
            body.textContent = example.prompt;
            button.appendChild(title);
            button.appendChild(body);
            examplesEl.appendChild(button);
          });
        }

        function csrfToken() {
          var meta = document.querySelector('meta[name="csrf-token"]');
          return meta ? meta.getAttribute('content') : '';
        }

        function countWords(text) {
          var trimmed = (text || '').trim();
          if (!trimmed) return 0;
          return trimmed.split(/\s+/).filter(Boolean).length;
        }

        function updateWordCount() {
          if (!promptEl || !wordCountEl) return;
          var words = countWords(promptEl.value);
          wordCountEl.textContent = words + ' / ' + maxWords + ' words';
          wordCountEl.classList.toggle('text-red-600', words > maxWords);
          wordCountEl.classList.toggle('font-semibold', words > maxWords);
        }

        if (promptEl) {
          promptEl.addEventListener('input', updateWordCount);
          updateWordCount();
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

        function setLoading(isLoading) {
          submitting = isLoading;
          if (loaderEl) {
            loaderEl.classList.toggle('hidden', !isLoading);
            loaderEl.classList.toggle('flex', isLoading);
          }
          if (promptEl) promptEl.disabled = isLoading;
          if (submitBtn) {
            submitBtn.disabled = isLoading;
            submitBtn.textContent = isLoading ? 'Generating…' : 'Generate draft';
          }
          cancelBtns.forEach(function (btn) {
            btn.disabled = isLoading;
            btn.classList.toggle('pointer-events-none', isLoading);
            btn.classList.toggle('opacity-40', isLoading);
          });
        }

        function openModal() {
          if (!modal) return;
          modal.classList.remove('hidden');
          modal.classList.add('flex');
          if (promptEl) {
            setTimeout(function () { promptEl.focus(); }, 100);
          }
        }

        function closeModal() {
          if (!modal || submitting) return;
          modal.classList.add('hidden');
          modal.classList.remove('flex');
        }

        function openFor(type) {
          if (submitting) return;
          activeType = (type === 'drip' || type === 'flow') ? type : 'chatbot';
          var copy = copyByType[activeType] || copyByType.chatbot;
          if (titleEl) titleEl.textContent = copy.title;
          if (subtitleEl) subtitleEl.textContent = copy.subtitle;
          if (promptEl) {
            promptEl.value = '';
            promptEl.setAttribute('placeholder', copy.placeholder);
          }
          renderExamples(activeType);
          setError('');
          setStatus('');
          setLoading(false);
          updateWordCount();
          openModal();
        }

        document.addEventListener('click', function (event) {
          var openBtn = event.target.closest('[data-automation-ai-open]');
          if (openBtn) {
            openFor(openBtn.getAttribute('data-automation-ai-type') || 'chatbot');
            return;
          }

          var exampleBtn = event.target.closest('[data-automation-ai-example]');
          if (exampleBtn && promptEl) {
            promptEl.value = exampleBtn.getAttribute('data-automation-ai-example') || '';
            updateWordCount();
            promptEl.focus();
            return;
          }

          if (event.target.closest('[data-automation-ai-cancel]')) {
            closeModal();
            return;
          }

          if (!event.target.closest('[data-automation-ai-submit]')) return;
          if (submitting) return;

          var prompt = promptEl ? promptEl.value.trim() : '';
          if (prompt.length < 8) {
            setError('Please write a short description (at least 8 characters).');
            return;
          }
          var words = countWords(prompt);
          if (words > maxWords) {
            setError('Please keep your description within ' + maxWords + ' words (currently ' + words + ').');
            return;
          }

          setError('');
          setStatus('');
          setLoading(true);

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
                  || (result.payload.errors && result.payload.errors.type && result.payload.errors.type[0])
                  || 'Unable to create with AI.';
                setLoading(false);
                setError(msg);
                return;
              }

              var editUrl = result.payload.result && result.payload.result.edit_url;
              setStatus(result.payload.message || 'Draft ready. Opening editor…');
              if (editUrl) {
                window.location.href = editUrl;
                return;
              }
              setLoading(false);
            })
            .catch(function () {
              setLoading(false);
              setError('Network error. Please try again.');
            });
        });

        if (modal) {
          modal.addEventListener('click', function (e) {
            if (e.target === modal) closeModal();
          });
        }

        document.addEventListener('keydown', function (event) {
          if (event.key === 'Escape' && submitting) {
            event.preventDefault();
            event.stopPropagation();
          }
        }, true);
      })();
    </script>
  @endonce
@endif
