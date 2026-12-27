/**
 * @file
 * Lists the findings under a text area or text field while the author types.
 *
 * These elements cannot mark text in place, so the findings go in a table
 * under the field, in a section that is closed until the author opens it,
 * or the text has an error. Selecting a finding selects its text in the
 * field. A value in CKEditor 5 with the Vale findings plugin is left to the
 * plugin, which marks the findings in the text, and has no list. A value in
 * any other editor gets the list, as that editor cannot mark them. Another
 * module can add actions to a finding through Drupal.vale.actions. They show
 * only where the finding's text can be changed in the field, and not for a
 * sentence with a tag in HTML source.
 *
 * The markup is core's: a details element with the classes the admin theme
 * styles, and a table in it. So it looks as the rest of the form does.
 *
 * The findings are advice. The save still checks every value on the server.
 */

((Drupal, drupalSettings, once, ValeText, ValeCommon) => {
  // How long typing must pause before the value is linted, in milliseconds.
  const DELAY = 800;

  // How long the findings must stay as they are before a screen reader is
  // told of them, in milliseconds.
  const ANNOUNCE_DELAY = 500;

  // The levels, with the worst first.
  const LEVELS = ['error', 'warning', 'suggestion'];

  /**
   * Gives the label of a level.
   *
   * @param {string} level
   *   The level.
   *
   * @return {string}
   *   The label.
   */
  function levelLabel(level) {
    if (level === 'error') {
      return Drupal.t('Error');
    }
    return level === 'warning' ? Drupal.t('Warning') : Drupal.t('Suggestion');
  }

  /**
   * Says how many findings a level has.
   *
   * @param {string} level
   *   The level.
   * @param {number} count
   *   How many.
   *
   * @return {string}
   *   Such as "2 errors".
   */
  function countLabel(level, count) {
    if (level === 'error') {
      return Drupal.formatPlural(count, '1 error', '@count errors');
    }
    return level === 'warning'
      ? Drupal.formatPlural(count, '1 warning', '@count warnings')
      : Drupal.formatPlural(count, '1 suggestion', '@count suggestions');
  }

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
   * Gives the text editor that holds a value.
   *
   * Another field on the form may share a text format that has an editor,
   * and a text field never gets one. So the field itself is asked: an editor
   * names the element it attaches to on that element's format selector.
   *
   * @param {HTMLElement} element
   *   The text area or text field.
   *
   * @return {object|null}
   *   The editor's settings for the chosen format, or NULL for none.
   */
  function editorOf(element) {
    const format = ValeText.formatElement(element);
    const editors = drupalSettings.editor && drupalSettings.editor.formats;
    return (
      (format &&
        element.id &&
        format.getAttribute('data-editor-for') === element.id &&
        editors &&
        editors[format.value]) ||
      null
    );
  }

  /**
   * Tells whether the editor of a value marks the findings itself.
   *
   * Only CKEditor 5 with the Vale findings plugin does.
   *
   * @param {HTMLElement} element
   *   The text area or text field.
   *
   * @return {boolean}
   *   TRUE when the chosen format's editor marks the findings.
   */
  function marksFindings(element) {
    const editor = editorOf(element);
    if (!editor || editor.editor !== 'ckeditor5' || !editor.editorSettings) {
      return false;
    }
    const { plugins } = editor.editorSettings;
    return (
      Array.isArray(plugins) && plugins.includes('valeFindings.ValeFindings')
    );
  }

  /**
   * Gives the CKEditor 5 instance attached to an element.
   *
   * @param {HTMLElement} element
   *   The text area.
   *
   * @return {object|null}
   *   The editor, or NULL when none is attached yet.
   */
  function ckeditorOf(element) {
    const id = element.getAttribute('data-ckeditor5-id');
    return (
      (id && Drupal.CKEditor5Instances && Drupal.CKEditor5Instances.get(id)) ||
      null
    );
  }

  /**
   * Tells whether the author can change a field's text.
   *
   * @param {HTMLElement} element
   *   The field.
   *
   * @return {boolean}
   *   FALSE when the field, or a fieldset around it, is disabled, or the
   *   field is read-only.
   */
  function isWritable(element) {
    return !element.readOnly && !element.matches(':disabled');
  }

  /**
   * The findings of one text area or text field.
   */
  class FindingsList {
    /**
     * Constructs a FindingsList.
     *
     * @param {HTMLTextAreaElement|HTMLInputElement} element
     *   The element that holds the value.
     */
    constructor(element) {
      this.element = element;
      this.value = JSON.parse(element.dataset.valeFindings);
      this.findings = [];
      this.text = element.value;
      // The CKEditor 5 instance whose changes the list follows.
      this.editor = null;
      this.checked = null;
      this.run = 0;
      // TRUE while the first check of the text has not answered.
      this.pending = false;
      // TRUE when the last check found nothing. Typing can move every
      // finding out of the text, which does not make the text clean.
      this.clean = false;
      // TRUE once the author has opened or closed the list.
      this.chosen = false;
      // What a screen reader was last told, and what it is told next.
      this.spoken = null;
      this.speaking = null;
      // The actions of each row, and the text they were made for. A row made
      // again for the same sentence keeps its actions, and a request they
      // sent.
      this.actions = [];
      this.shown = [];
      this.shownText = '';

      this.box = make('div', 'vale-findings js-vale-findings');
      this.box.hidden = true;
      // One line, in the place and style of a field's description, for a
      // text with no findings to list.
      this.status = make('div', 'vale-findings__status form-item__description');
      this.status.hidden = true;
      // Core's details markup, with the classes Claro styles it by.
      this.details = make('details', 'vale-findings__details claro-details');
      this.details.hidden = true;
      this.summary = make(
        'summary',
        'vale-findings__summary claro-details__summary',
      );
      // A click is also what the keyboard gives a summary.
      this.summary.addEventListener('click', () => {
        this.chosen = true;
      });
      // The table scrolls in this region, so the keyboard must reach it.
      this.region = make(
        'div',
        'vale-findings__region claro-details__wrapper details-wrapper',
      );
      this.region.tabIndex = 0;
      this.region.setAttribute('role', 'region');
      this.region.setAttribute(
        'aria-label',
        Drupal.t('Vale findings for @label', { '@label': this.label() }),
      );
      const table = make('table', 'vale-findings__table');
      const head = make('tr', 'vale-findings__head');
      [Drupal.t('Level'), Drupal.t('Text'), Drupal.t('Finding')].forEach(
        (title) => {
          const cell = make('th', 'vale-findings__heading', title);
          cell.scope = 'col';
          head.append(cell);
        },
      );
      const thead = document.createElement('thead');
      thead.append(head);
      this.items = document.createElement('tbody');
      table.append(thead, this.items);
      this.region.append(table);
      this.details.append(this.summary, this.region);
      this.box.append(this.status, this.details);
      (element.closest('.js-form-item') || element).after(this.box);

      this.schedule = Drupal.debounce(() => this.lint(), DELAY);
      element.addEventListener('input', () => {
        this.move();
        this.schedule();
      });
      const format = ValeText.formatElement(element);
      if (format) {
        // Findings for one format say nothing of the text in another. So
        // they go, and a check that is still running is not shown.
        format.addEventListener('change', () => {
          this.run += 1;
          this.findings = [];
          this.checked = null;
          this.clean = false;
          this.pending = false;
          this.render();
          this.schedule();
        });
      }
      // A text editor marks the element it attaches to. The list goes when
      // an editor that marks findings attaches, and comes back when it is
      // detached. Another editor's text is followed from then on.
      if (typeof MutationObserver === 'function') {
        new MutationObserver(() => {
          this.watch();
          this.lint();
        }).observe(element, {
          attributes: true,
          attributeFilter: [
            'data-ckeditor5-id',
            'data-editor-active-text-format',
          ],
        });
      }
      this.watch();
      this.lint();
    }

    /**
     * Gives the text of the value.
     *
     * CKEditor 5 does not keep the text area up to date while the author
     * types, so its text comes from the editor.
     *
     * @return {string}
     *   The text.
     */
    textOf() {
      const editor = ckeditorOf(this.element);
      return editor ? editor.getData() : this.element.value;
    }

    /**
     * Follows the text in a CKEditor 5 instance with no Vale plugin.
     *
     * The editor is made after it names the element, so this waits for it.
     *
     * @return {boolean}
     *   TRUE when this starts following an editor.
     */
    watch() {
      const id = this.element.getAttribute('data-ckeditor5-id');
      if (!id) {
        return false;
      }
      const editor = ckeditorOf(this.element);
      if (!editor) {
        // Stop waiting once the field leaves the page or the editor goes.
        // The callers check the text now, so a later find checks it again.
        window.setTimeout(() => {
          if (
            this.element.isConnected &&
            this.element.getAttribute('data-ckeditor5-id') === id &&
            this.watch()
          ) {
            this.lint();
          }
        }, 100);
        return false;
      }
      if (editor === this.editor) {
        return false;
      }
      this.editor = editor;
      editor.model.document.on('change:data', () => {
        // The editor was detached, or another one took its place.
        if (ckeditorOf(this.element) !== editor) {
          return;
        }
        this.move();
        this.schedule();
      });
      return true;
    }

    /**
     * Gives the field's label, for a screen reader.
     *
     * @return {string}
     *   The label.
     */
    label() {
      const label = this.element.labels && this.element.labels[0];
      return (
        (label && label.textContent.trim()) ||
        this.element.getAttribute('aria-label') ||
        this.element.name
      );
    }

    /**
     * Keeps each finding at its text while the value changes.
     */
    move() {
      const text = this.textOf();
      this.findings = ValeText.remap(this.findings, this.text, text);
      // The last check found this text clean. It says nothing of new text.
      if (text !== this.text) {
        this.clean = false;
      }
      this.text = text;
      this.render();
    }

    /**
     * Lints the value, as the save would.
     *
     * @return {Promise<void>}
     *   Resolves once the list shows the result.
     */
    async lint() {
      this.run += 1;
      const { run } = this;
      const text = this.textOf();
      if (marksFindings(this.element) || text.trim() === '') {
        this.findings = [];
        this.checked = null;
        this.pending = false;
        this.clean = false;
        this.text = text;
        this.render();
        return;
      }
      // Nothing is known about the text yet, so the field says it is
      // being checked.
      if (
        this.checked === null ||
        (this.findings.length === 0 && !this.clean)
      ) {
        this.pending = true;
        this.render();
      }
      let result;
      try {
        result = await Drupal.vale.lint({
          ...this.value,
          text,
          format: ValeText.formatOf(this.element),
        });
      } catch (e) {
        // The check failed, such as when the server was busy. The next
        // pause in typing tries again.
        result = { checked: false, alerts: [] };
      }
      // A later run, or more typing, makes this result stale.
      if (run !== this.run || text !== this.textOf()) {
        return;
      }
      this.pending = false;
      this.checked = result.checked;
      this.text = text;
      // The text was not checked, not found clean. The list keeps the
      // findings it has, and says the text was not checked.
      if (!result.checked) {
        this.render();
        return;
      }
      this.findings = [];
      this.clean = result.alerts.length === 0;
      result.alerts.forEach((alert) => {
        const offsets = ValeText.offsetsOf(text, alert.line, [
          alert.start,
          alert.end,
        ]);
        if (offsets) {
          this.findings.push({ alert, start: offsets[0], end: offsets[1] });
        }
      });
      this.render();
    }

    /**
     * Selects a finding's text in the field.
     *
     * @param {object} finding
     *   The finding.
     */
    select(finding) {
      this.element.focus();
      this.element.setSelectionRange(finding.start, finding.end);
    }

    /**
     * Gives what an action needs to work on a finding.
     *
     * @param {{finding: object}} ref
     *   Holds the finding. A row made again puts its new finding here.
     *
     * @return {object}
     *   The context, as Drupal.vale.actions describes it.
     */
    context(ref) {
      const { element } = this;
      // The sentence an action was last given. A rewrite of it must not go
      // over text the author has changed since.
      let given = null;
      // The sentence has no tags, so a rewrite of it adds none to HTML
      // source. One could change what is around the sentence.
      const clean = (text) =>
        this.holdsHtml() ? ValeText.withoutTags(text) : text;
      // The finding can have moved since the last call.
      const sentenceSpan = () =>
        ValeText.rewritableSentenceOf(
          element.value,
          ref.finding.start,
          ref.finding.end,
          this.holdsHtml(),
        );
      return {
        field: {
          entity_type: this.value.entityType,
          bundle: this.value.bundle,
          field: this.value.field,
          id: this.value.entityId === undefined ? null : this.value.entityId,
          format: ValeText.formatOf(element),
          langcode: this.value.langcode || null,
        },
        sentence: () => {
          const span = sentenceSpan();
          given = span ? element.value.slice(...span) : null;
          return given || '';
        },
        replace: (text) => {
          const span = sentenceSpan();
          if (
            !span ||
            given === null ||
            element.value.slice(...span) !== given ||
            !isWritable(element)
          ) {
            return false;
          }
          element.setRangeText(clean(text), ...span, 'end');
          // The list hears of the change as it does of typing.
          element.dispatchEvent(new Event('input', { bubbles: true }));
          element.focus();
          return true;
        },
        show: clean,
        // A row stays until the text changes.
        keep: () => {},
      };
    }

    /**
     * Tells whether the field holds HTML source.
     *
     * @return {boolean}
     *   TRUE when Vale reads the value as HTML.
     */
    holdsHtml() {
      const settings = drupalSettings.vale || {};
      const key = `${this.value.entityType}.${this.value.bundle}.${this.value.field}`;
      const field = settings.fields && settings.fields[key];
      return (
        Boolean(field) &&
        ValeCommon.isHtml(
          ValeCommon.extension(
            field,
            ValeText.formatOf(this.element),
            settings,
          ),
        )
      );
    }

    /**
     * Gives the actions of a finding.
     *
     * A row made again for the same sentence gets the actions it had, so a
     * request they sent still shows its answer.
     *
     * @param {object} finding
     *   The finding.
     *
     * @return {Array<HTMLElement>}
     *   The actions.
     */
    actionsOf(finding) {
      // An action changes the text, so it is offered only where the text
      // can be selected and changed.
      if (editorOf(this.element) || !isWritable(this.element)) {
        return [];
      }
      const span = ValeText.rewritableSentenceOf(
        this.text,
        finding.start,
        finding.end,
        this.holdsHtml(),
      );
      if (!span) {
        return [];
      }
      const [from, to] = span;
      const sentence = this.text.slice(from, to);
      const same = [
        finding.alert.rule,
        finding.alert.message,
        finding.start - from,
        finding.end - from,
        sentence,
      ].join('\n');
      // Two sentences can be the same, so they are told apart by their place.
      const { start, end } = finding;
      const n = this.actions.findIndex(
        (item) => item.same === same && item.start === start,
      );
      let kept;
      if (n >= 0) {
        [kept] = this.actions.splice(n, 1);
        kept.ref.finding = finding;
      } else {
        const ref = { finding };
        kept = {
          same,
          start,
          end,
          ref,
          elements: Drupal.vale.actionElements(
            finding.alert,
            this.context(ref),
          ),
        };
      }
      this.shown.push(kept);
      return kept.elements;
    }

    /**
     * Makes the row of a finding.
     *
     * @param {object} finding
     *   The finding.
     *
     * @return {HTMLTableRowElement}
     *   The row.
     */
    row(finding) {
      const { alert } = finding;
      const level = LEVELS.includes(alert.level) ? alert.level : 'suggestion';
      const row = make('tr', `vale-findings__row vale-findings__row--${level}`);
      // Core's classes for a row of a status table.
      if (level !== 'suggestion') {
        row.classList.add(`color-${level}`);
      }

      const label = make('span', 'vale-findings__level');
      label.append(ValeText.icon(level), levelLabel(level));
      const levelCell = make(
        'td',
        'vale-findings__cell vale-findings__cell--level',
      );
      levelCell.append(label);

      const textCell = make(
        'td',
        'vale-findings__cell vale-findings__cell--text',
      );
      const found = this.text.slice(finding.start, finding.end);
      if (editorOf(this.element)) {
        // The text cannot be selected in an editor, so it is only shown. An
        // editor holds HTML, and a match can take in a tag, so the author
        // sees the text without its markup.
        textCell.append(
          make('span', 'vale-findings__found', ValeText.htmlText(found).text),
        );
      } else {
        // The button shows the text. Its name also says what it does.
        const button = make('button', 'vale-findings__select link');
        button.type = 'button';
        button.append(
          make(
            'span',
            'visually-hidden',
            `${Drupal.t('Select this text in the field:')} `,
          ),
          found,
        );
        button.addEventListener('click', () => this.select(finding));
        button.dataset.valeFinding = [
          alert.rule,
          finding.start,
          finding.end,
        ].join(':');
        textCell.append(button);
      }
      const actions = this.actionsOf(finding);

      const about = make('div', 'vale-findings__about');
      about.append(make('code', 'vale-findings__rule', alert.rule));
      if (ValeText.isWebLink(alert.link)) {
        about.append(' ', ValeText.ruleLink(alert, 'vale-findings__link'));
      }
      const findingCell = make(
        'td',
        'vale-findings__cell vale-findings__cell--finding',
      );
      findingCell.append(
        make('div', 'vale-findings__message', alert.message),
        about,
      );
      if (actions.length > 0) {
        const group = make('div', 'vale-findings__actions');
        group.append(...actions);
        findingCell.append(group);
      }

      row.append(levelCell, textCell, findingCell);
      return row;
    }

    /**
     * Shows the findings.
     */
    render() {
      const counts = ValeText.levelCounts(this.findings);
      const total = this.findings.length;

      let status = '';
      let sign = '';
      if (this.pending) {
        status = Drupal.t('Vale is checking this text...');
        sign = 'checking';
      } else if (this.checked === false) {
        status = Drupal.t(
          'Vale could not check this text. It is still checked when you save.',
        );
        sign = 'warning';
      } else if (this.checked && total === 0 && this.clean) {
        status = Drupal.t('Vale: no findings.');
        sign = 'none';
      }
      if (this.status.textContent !== status) {
        this.status.replaceChildren(
          ...(status === ''
            ? []
            : [ValeText.icon(sign), make('span', '', status)]),
        );
      }
      this.status.hidden = status === '';
      this.details.hidden = total === 0;
      this.box.hidden = status === '' && total === 0;
      this.announce(counts, total);
      if (total === 0) {
        this.summary.replaceChildren();
        this.items.replaceChildren();
        this.actions = [];
        return;
      }

      const parts = [
        make(
          'span',
          'vale-findings__total',
          Drupal.formatPlural(
            total,
            'Vale: 1 finding',
            'Vale: @count findings',
          ),
        ),
      ];
      LEVELS.filter((level) => counts[level] > 0).forEach((level) => {
        const count = make(
          'span',
          `vale-findings__count vale-findings__count--${level}`,
        );
        count.append(ValeText.icon(level), countLabel(level, counts[level]));
        // The comma is for a screen reader, which reads the counts as one
        // sentence. The gap between them shows it to the eye.
        parts.push(make('span', 'visually-hidden', ', '), count);
      });
      this.summary.replaceChildren(...parts);

      // The rows are made again, and stay scrolled where they were.
      const scrolled = this.region.scrollTop;
      // A finding the author has tabbed to keeps the focus when it is still
      // listed, so Enter still selects its text.
      const active = document.activeElement;
      const focused = this.items.contains(active)
        ? active.dataset.valeFinding
        : null;
      // The actions each row is given, which are kept for the next time.
      this.shown = [];
      this.actions = ValeText.remap(this.actions, this.shownText, this.text);
      this.items.replaceChildren(
        ...ValeText.byLevel(this.findings).map((finding) => this.row(finding)),
      );
      this.actions = this.shown;
      this.shownText = this.text;
      this.region.scrollTop = scrolled;
      // A kept action loses the focus when its row is made again.
      if (
        !focused &&
        active !== document.activeElement &&
        this.items.contains(active)
      ) {
        active.focus();
      }
      if (focused) {
        const again = Array.from(
          this.items.querySelectorAll('[data-vale-finding]'),
        ).find((item) => item.dataset.valeFinding === focused);
        if (again) {
          again.focus();
        }
      }
      this.details.open = ValeText.opens(
        counts,
        this.chosen,
        this.details.open,
      );
    }

    /**
     * Tells a screen reader of the findings, when they change.
     *
     * It waits for the findings to stay as they are for a moment, so that
     * typing is not talked over.
     *
     * @param {{error: number, warning: number, suggestion: number}} counts
     *   How many findings each level has.
     * @param {number} total
     *   How many findings there are.
     */
    announce(counts, total) {
      if (this.pending) {
        return;
      }
      const label = { '@label': this.label() };
      let next;
      window.clearTimeout(this.speaking);
      if (
        this.checked === null ||
        (total === 0 && this.checked && !this.clean)
      ) {
        // There is no text, or its findings are not known yet.
        return;
      }
      if (this.checked === false) {
        next = {
          key: 'unchecked',
          message: Drupal.t('Vale could not check the text in @label.', label),
        };
      } else if (total === 0) {
        next = {
          key: 'none',
          message: Drupal.t('Vale: no findings in @label', label),
        };
      } else {
        next = {
          key: LEVELS.map((level) => counts[level]).join(':'),
          message: Drupal.formatPlural(
            total,
            'Vale: 1 finding in @label',
            'Vale: @count findings in @label',
            label,
          ),
        };
      }
      this.speaking = window.setTimeout(() => {
        if (next.key === this.spoken) {
          return;
        }
        // A text that is clean when the form opens needs no word.
        const quiet = next.key === 'none' && this.spoken === null;
        this.spoken = next.key;
        if (!quiet) {
          Drupal.announce(next.message);
        }
      }, ANNOUNCE_DELAY);
    }
  }

  /**
   * Lists the findings under each text area and text field Vale checks.
   *
   * @type {Drupal~behavior}
   *
   * @prop {Drupal~behaviorAttach} attach
   *   Starts linting each field's value.
   */
  Drupal.behaviors.valeFindings = {
    attach(context) {
      once(
        'vale-findings',
        'textarea[data-vale-findings], input[data-vale-findings]',
        context,
      ).forEach((element) => {
        // eslint-disable-next-line no-new
        new FindingsList(element);
      });
    },
  };
})(Drupal, drupalSettings, once, window.ValeText, window.ValeCommon);
