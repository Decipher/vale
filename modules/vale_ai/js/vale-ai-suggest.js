/**
 * @file
 * Adds a "Suggest a rewrite" action to each Vale finding.
 *
 * The action sends the finding's sentence to POST /vale/suggest, where the
 * site's chat model rewrites it. The author sees the rewrite and uses it or
 * dismisses it. Nothing is sent before the author selects the action, and the
 * text changes only when they use the rewrite.
 *
 * The page has the endpoint's address in drupalSettings.vale.suggest only
 * when the author may use it and the site has a chat model. With no address
 * there is no action.
 */

((Drupal, drupalSettings) => {
  // How long to wait for a rewrite, in milliseconds. A model can be slow,
  // and it may be sent the sentence twice.
  const TIMEOUT = 60000;

  // The CSRF token the endpoint needs, once it is fetched.
  let token = null;

  /**
   * Makes an element with a class and some text.
   *
   * @param {string} tag
   *   The element's name.
   * @param {string} className
   *   Its class.
   * @param {string} [text]
   *   Its text.
   *
   * @return {HTMLElement}
   *   The element.
   */
  function make(tag, className, text) {
    const element = document.createElement(tag);
    element.className = className;
    if (text !== undefined) {
      element.textContent = text;
    }
    return element;
  }

  /**
   * Makes a button.
   *
   * @param {string} className
   *   Its class.
   * @param {string} text
   *   Its text.
   *
   * @return {HTMLButtonElement}
   *   The button.
   */
  function makeButton(className, text) {
    const button = make('button', `${className} button button--small`, text);
    button.type = 'button';
    return button;
  }

  /**
   * Gets a rewrite of a sentence from the server.
   *
   * @param {object} field
   *   The field the sentence is in, as a context of Drupal.vale.actions
   *   gives it.
   * @param {string} text
   *   The sentence.
   *
   * @return {Promise<{suggestion: (string|null), message: string}>}
   *   The rewrite, or the reason there is none.
   */
  async function ask(field, text) {
    const settings = drupalSettings.vale;
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), TIMEOUT);
    try {
      // The token is the session's, so it is fetched once.
      if (!token) {
        token = fetch(settings.browser.token, {
          credentials: 'same-origin',
          signal: controller.signal,
        })
          .then((response) => {
            if (!response.ok) {
              throw new Error(`Vale token: HTTP ${response.status}`);
            }
            return response.text();
          })
          .catch((e) => {
            token = null;
            throw e;
          });
      }
      const response = await fetch(settings.suggest, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': await token,
        },
        body: JSON.stringify({ ...field, text }),
        signal: controller.signal,
      });
      if (response.status === 429 || response.status === 503) {
        // The server says why, in the author's language. Another server in
        // front of the site can answer in its place, with no such line.
        const refused = await response.json().catch(() => ({}));
        const fallback =
          response.status === 429
            ? Drupal.t('Too many rewrites. Try again shortly.')
            : Drupal.t('Vale is busy. Try again shortly.');
        return {
          suggestion: null,
          message:
            typeof refused.message === 'string' ? refused.message : fallback,
        };
      }
      if (!response.ok) {
        throw new Error(`Vale suggest: HTTP ${response.status}`);
      }
      const result = await response.json();
      return {
        suggestion:
          typeof result.suggestion === 'string' ? result.suggestion : null,
        message: typeof result.message === 'string' ? result.message : '',
      };
    } finally {
      clearTimeout(timer);
    }
  }

  /**
   * Makes the action of one finding.
   *
   * @param {object} alert
   *   The alert.
   * @param {object} context
   *   The context, as Drupal.vale.actions describes it.
   *
   * @return {HTMLElement|null}
   *   The action, or NULL when the page has no address for the endpoint.
   */
  function suggestAction(alert, context) {
    if (!drupalSettings.vale || !drupalSettings.vale.suggest) {
      return null;
    }
    const box = make('div', 'vale-suggest');
    const button = makeButton(
      'vale-suggest__ask',
      Drupal.t('Suggest a rewrite'),
    );
    // The status takes the focus while the button cannot hold it.
    const status = make('div', 'vale-suggest__status');
    status.tabIndex = -1;
    status.hidden = true;
    const result = make('div', 'vale-suggest__result');
    result.hidden = true;
    box.append(button, status, result);

    /**
     * Shows a line of status, and tells a screen reader of it.
     *
     * @param {string} message
     *   The line.
     * @param {boolean} focused
     *   Whether the action had the focus, so that it keeps it.
     */
    const say = (message, focused) => {
      status.textContent = message;
      status.hidden = false;
      if (focused) {
        status.focus();
      }
      // A finding that has left the page has nothing to tell.
      if (box.isConnected) {
        Drupal.announce(message);
      }
    };

    /**
     * Puts the action back as it was, with a line that says why.
     *
     * @param {string} message
     *   The line.
     */
    const reset = (message) => {
      const focused = box.contains(document.activeElement);
      result.hidden = true;
      result.replaceChildren();
      button.disabled = false;
      say(message, false);
      if (focused) {
        button.focus();
      }
      context.keep(false);
    };

    button.addEventListener('click', async () => {
      const focused = document.activeElement === button;
      const sentence = context.sentence();
      if (sentence.trim() === '') {
        say(Drupal.t('This text has changed. Try again.'), false);
        return;
      }
      // The server counts characters, not the UTF-16 units of length.
      const longest = drupalSettings.vale.suggestMaxLength;
      if (longest && Array.from(sentence).length > longest) {
        say(
          Drupal.t(
            'This sentence is too long for a rewrite. Shorten it, then try again.',
          ),
          false,
        );
        return;
      }
      button.disabled = true;
      context.keep(true);
      say(Drupal.t('Asking for a rewrite...'), focused);
      let answer;
      try {
        answer = await ask(context.field, sentence);
      } catch (e) {
        reset(Drupal.t('The rewrite could not be fetched. Try again later.'));
        return;
      }
      if (answer.suggestion === null) {
        reset(answer.message || Drupal.t('There is no rewrite.'));
        return;
      }

      const text = make(
        'div',
        'vale-suggest__text',
        context.show(answer.suggestion),
      );
      const use = makeButton(
        'vale-suggest__use button--primary',
        Drupal.t('Use it'),
      );
      const dismiss = makeButton('vale-suggest__dismiss', Drupal.t('Dismiss'));
      use.addEventListener('click', () => {
        if (context.replace(answer.suggestion)) {
          result.hidden = true;
          status.hidden = true;
          context.keep(false);
          Drupal.announce(Drupal.t('The rewrite is in the text.'));
        } else {
          reset(
            Drupal.t('This text has changed, or cannot be edited. Try again.'),
          );
        }
      });
      dismiss.addEventListener('click', () => {
        reset(Drupal.t('Rewrite dismissed.'));
      });
      const buttons = make('div', 'vale-suggest__buttons');
      buttons.append(use, dismiss);
      result.replaceChildren(text, buttons);
      result.hidden = false;
      const inside = box.contains(document.activeElement);
      say(
        Drupal.t('Suggested rewrite: @text', {
          '@text': context.show(answer.suggestion),
        }),
        false,
      );
      // The line is told, and the rewrite itself shows under it.
      status.textContent = Drupal.t('Suggested rewrite:');
      if (inside) {
        use.focus();
      }
    });
    return box;
  }

  Drupal.vale = Drupal.vale || {};
  Drupal.vale.actions = Drupal.vale.actions || [];
  Drupal.vale.actions.push(suggestAction);
})(Drupal, drupalSettings);
