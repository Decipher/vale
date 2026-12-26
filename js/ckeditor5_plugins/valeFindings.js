/**
 * @file
 * A CKEditor 5 plugin that marks each finding in the text while it is typed.
 *
 * Hovering a mark, or moving the caret into one, shows the rule, the message
 * and the rule's link in a card. When another module adds actions to the
 * card, Ctrl+. moves the focus from the editor to them, or Cmd+. on macOS,
 * and Escape moves it back. The toolbar button hides the marks. The plugin works
 * only in a field Vale checks, whose form display shows findings: the field's
 * text area then has a data-vale-findings attribute.
 *
 * It is plain JavaScript, so it needs no build step. It takes the CKEditor 5
 * classes from the build that Drupal core ships: the UMD bundle on Drupal 12
 * and later, the DLL on Drupal 11.
 *
 * The marks are advice. The save still checks every value on the server.
 */

((Drupal, CKEditor5, ValeText) => {
  // Drupal 12 deprecates CKEditor5.dll() and Drupal 13 removes it. Check for
  // Plugin, not only the global, because the CKEditor 4 module also sets
  // window.CKEDITOR.
  // @see https://www.drupal.org/node/3581531
  const { Plugin, ButtonView } = window.CKEDITOR?.Plugin
    ? window.CKEDITOR
    : {
        Plugin: CKEditor5.dll('./src/core.js').Plugin,
        ButtonView: CKEditor5.dll('./src/ui.js').ButtonView,
      };

  // How long typing must pause before the value is linted, in milliseconds.
  const DELAY = 800;

  // The toolbar icon, as in icons/vale-findings.svg.
  const ICON =
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path d="M3.5 2h2.4L10 12.2 14.1 2h2.4L11 15H9z"/><path d="M2 17.5c1.3 0 1.3-1 2.7-1s1.3 1 2.6 1 1.3-1 2.7-1 1.3 1 2.6 1 1.3-1 2.7-1 1.4 1 2.7 1V19c-1.3 0-1.3-1-2.7-1s-1.3 1-2.7 1-1.3-1-2.6-1-1.3 1-2.7 1-1.3-1-2.6-1-1.4 1-2.7 1z"/></svg>';

  /**
   * Gives the text in a model range.
   *
   * @param {module:engine/model/range~Range} range
   *   The range.
   *
   * @return {string}
   *   The text.
   */
  function rangeText(range) {
    return Array.from(range.getItems())
      .filter((item) => item.is('$textProxy'))
      .map((item) => item.data)
      .join('');
  }

  /**
   * Marks Vale's findings in the editor.
   */
  class ValeFindings extends Plugin {
    /**
     * {@inheritdoc}
     */
    static get pluginName() {
      return 'ValeFindings';
    }

    /**
     * {@inheritdoc}
     */
    init() {
      const { editor } = this;
      const source = editor.sourceElement;
      this.value =
        source && source.dataset.valeFindings
          ? JSON.parse(source.dataset.valeFindings)
          : null;
      // The alert and text of each marker, by the marker's name.
      this.found = new Map();
      this.draws = 0;
      this.run = 0;
      this.version = 0;
      this.card = null;
      this.byCaret = false;
      this.set('shown', true);
      // FALSE when the last check failed. The marks are then from an
      // earlier check, and the toolbar button says so.
      this.set('checked', true);
      // TRUE until the first check answers, so the toolbar button can say
      // the text is still being checked.
      this.set('pending', false);

      editor.ui.componentFactory.add('valeFindings', (locale) => {
        const button = new ButtonView(locale);
        button.set({
          label: Drupal.t('Vale findings'),
          icon: ICON,
          tooltip: this.value
            ? Drupal.t('Show or hide Vale findings')
            : Drupal.t('Vale does not check this field'),
          isToggleable: true,
          isEnabled: Boolean(this.value),
        });
        button.bind('isOn').to(this, 'shown');
        if (this.value) {
          button
            .bind('tooltip')
            .to(this, 'checked', this, 'pending', (checked, pending) => {
              if (pending) {
                return Drupal.t('Vale is checking this text');
              }
              return checked
                ? Drupal.t('Show or hide Vale findings')
                : Drupal.t('Vale could not check this text');
            });
          button
            .bind('class')
            .to(this, 'checked', this, 'pending', (checked, pending) => {
              if (pending) {
                return 'vale-findings-button vale-findings-button--checking';
              }
              return checked
                ? 'vale-findings-button'
                : 'vale-findings-button vale-findings-button--unchecked';
            });
        }
        this.listenTo(button, 'execute', () => {
          this.shown = !this.shown;
        });
        return button;
      });

      if (!this.value) {
        return;
      }

      // The selection lists only the marker groups it is told to watch.
      // Without this, moving the caret into a finding opens no card.
      editor.model.document.selection.observeMarkers('vale');

      editor.conversion.for('editingDowncast').markerToHighlight({
        model: 'vale',
        view: (data) => {
          const found = this.found.get(data.markerName);
          const level = found ? found.alert.level : 'suggestion';
          return {
            classes: ['vale-mark', `vale-mark--${level}`],
            attributes: { 'data-vale-marker': data.markerName },
          };
        },
      });

      this.schedule = Drupal.debounce(() => this.lint(), DELAY);
      this.listenTo(editor.model.document, 'change:data', () => {
        this.version += 1;
        this.prune();
        this.schedule();
      });
      this.on('change:shown', () => {
        if (this.shown) {
          this.lint();
        } else {
          this.clear();
        }
      });
      this.listenTo(editor.editing.view, 'render', () => this.caret());
      editor.on('ready', () => {
        const root = editor.editing.view.getDomRoot();
        // An editor in a dialog keeps its card in the dialog, which is drawn
        // over the rest of the page.
        this.card = new Drupal.vale.Card(
          root ? root.closest('dialog, .ui-dialog, main, [role="main"]') : null,
        );
        this.onOver = (event) => {
          const mark = event.target.closest('[data-vale-marker]');
          if (mark) {
            this.byCaret = false;
            this.open(mark);
          }
        };
        this.onOut = (event) => {
          if (event.target.closest('[data-vale-marker]')) {
            this.card.hideSoon();
          }
        };
        root.addEventListener('mouseover', this.onOver);
        root.addEventListener('mouseout', this.onOut);
        // Escape in the card gives the focus back to the text.
        this.card.back = () => editor.editing.view.focus();
        this.card.home = root;
        this.lint();
      });
      // The keyboard's way to the card's buttons. The card is not in the
      // tab order of the text, so a key moves the focus to it.
      this.listenTo(editor.editing.view.document, 'keydown', (event, data) => {
        const key = data.domEvent;
        if (
          key &&
          key.key === '.' &&
          (key.ctrlKey || key.metaKey) &&
          !key.altKey &&
          this.card &&
          this.card.hasActions() &&
          this.card.focus()
        ) {
          data.preventDefault();
          event.stop();
        }
      });
    }

    /**
     * Gives the range of the sentence a mark is in.
     *
     * The rule is that of ValeText.sentenceOf(), and the sentence never
     * leaves the mark's block.
     *
     * @param {string} name
     *   The marker's name.
     *
     * @return {module:engine/model/range~Range|null}
     *   The range, or NULL when the mark is gone.
     */
    sentenceRange(name) {
      const { model } = this.editor;
      const marker = model.markers.get(name);
      if (!marker) {
        return null;
      }
      const range = marker.getRange();
      const block = range.start.parent;
      if (range.root.rootName === '$graveyard' || !block.is('element')) {
        return null;
      }
      // One character for each offset in the block. A line break ends a
      // sentence, and any other object in the text does not.
      let text = '';
      Array.from(block.getChildren()).forEach((child) => {
        if (child.is('$text')) {
          text += child.data;
        } else {
          text += child.is('element', 'softBreak') ? '\n' : '\ufffc';
        }
      });
      const end =
        range.end.parent === block ? range.end.offset : block.maxOffset;
      const [from, to] = ValeText.sentenceOf(text, range.start.offset, end);
      return model.createRange(
        model.createPositionAt(block, from),
        model.createPositionAt(block, to),
      );
    }

    /**
     * Gives the HTML of a range, as the editor's data holds it.
     *
     * @param {module:engine/model/range~Range} range
     *   The range.
     *
     * @return {string}
     *   The HTML, with its inline formatting such as links and bold.
     */
    htmlOf(range) {
      const { model, data } = this.editor;
      return data.stringify(
        model.getSelectedContent(model.createSelection(range)),
      );
    }

    /**
     * Gives what an action needs to work on a mark's finding.
     *
     * @param {string} name
     *   The marker's name.
     *
     * @return {object}
     *   The context, as Drupal.vale.actions describes it.
     */
    context(name) {
      const { editor } = this;
      const source = editor.sourceElement;
      // The sentence an action was last given. A rewrite of it must not go
      // over text the author has changed since.
      let given = null;
      const context = {
        field: {
          entity_type: this.value.entityType,
          bundle: this.value.bundle,
          field: this.value.field,
          id: this.value.entityId === undefined ? null : this.value.entityId,
          format:
            source.getAttribute('data-editor-active-text-format') ||
            ValeText.formatOf(source),
          langcode: this.value.langcode || null,
        },
        sentence: () => {
          const range = this.sentenceRange(name);
          given = range ? this.htmlOf(range) : null;
          return given || '';
        },
        replace: (html) => {
          const range = this.sentenceRange(name);
          if (
            editor.isReadOnly ||
            !range ||
            given === null ||
            this.htmlOf(range) !== given
          ) {
            return false;
          }
          // The block is the context, so the rewrite is read as text in it
          // and keeps its inline formatting. One change is one undo step.
          const fragment = editor.data.parse(html, range.start.parent);
          if (fragment.childCount === 0) {
            return false;
          }
          editor.model.change(() => {
            editor.model.insertContent(fragment, range);
          });
          // The mark goes with the text, and its card with it.
          editor.editing.view.focus();
          return true;
        },
        show: (html) => ValeText.htmlText(html).text,
        keep: (on) => {
          // The answer to a request can come after its card has closed. It
          // must not change the card that is open by then.
          if (this.card && this.card.context === context) {
            this.card.keep(on);
          }
        },
      };
      return context;
    }

    /**
     * Gives the names of the markers this plugin added.
     *
     * @return {Array<string>}
     *   The names.
     */
    markers() {
      return Array.from(this.editor.model.markers.getMarkersGroup('vale')).map(
        (marker) => marker.name,
      );
    }

    /**
     * Shows the card of a mark.
     *
     * @param {HTMLElement} mark
     *   The mark's element.
     */
    open(mark) {
      const name = mark.dataset.valeMarker;
      const found = this.found.get(name);
      if (found && this.card) {
        const open = this.card.isOpen() && this.card.alert === found.alert;
        this.card.show(
          found.alert,
          mark.getBoundingClientRect(),
          // An action changes the text, which a read-only editor does not
          // allow.
          this.editor.isReadOnly ? undefined : this.context(name),
        );
        // A card kept open for another finding is not replaced.
        if (!open && this.card.alert === found.alert) {
          const range = this.sentenceRange(name);
          this.sentence = { name, html: range ? this.htmlOf(range) : null };
        }
      }
    }

    /**
     * Shows the card of the mark the caret is in, for keyboard users.
     */
    caret() {
      if (!this.card) {
        return;
      }
      const { selection } = this.editor.model.document;
      const marker = Array.from(selection.markers).find((item) =>
        item.name.startsWith('vale:'),
      );
      const root = this.editor.editing.view.getDomRoot();
      const mark =
        marker && selection.isCollapsed && root
          ? root.querySelector(
              `[data-vale-marker="${CSS.escape(marker.name)}"]`,
            )
          : null;
      if (mark) {
        this.byCaret = true;
        this.open(mark);
        // The focus stays in the editor, so a screen reader is told the
        // finding the caret is in, once for each finding.
        const found = this.found.get(marker.name);
        if (found && this.told !== marker.name) {
          this.told = marker.name;
          const told = Drupal.t('Vale @level: @message', {
            '@level': found.alert.level,
            '@message': found.alert.message,
          });
          // The keys are told only when the card has something to move to.
          Drupal.announce(
            this.card.hasActions()
              ? `${told} ${Drupal.t(
                  'Press Control or Command and full stop to move to the actions for this finding.',
                )}`
              : told,
          );
        }
      } else if (this.byCaret) {
        this.byCaret = false;
        this.told = null;
        // A card the author is using stays open.
        this.card.leave();
      }
    }

    /**
     * Lints the editor's data, as the save would.
     *
     * @return {Promise<void>}
     *   Resolves once the marks show the result.
     */
    async lint() {
      if (!this.shown || this.destroyed) {
        return;
      }
      const { editor } = this;
      this.run += 1;
      const { run, version } = this;
      const text = editor.getData();
      // Each check says it is running. Only the newest one says it is done,
      // so a slow check does not leave the button saying so after it.
      this.pending = true;
      // While Drupal waits for the author to confirm a change of format, the
      // selector names the new one and the editor still holds the old text.
      const source = editor.sourceElement;
      const format =
        source.getAttribute('data-editor-active-text-format') ||
        ValeText.formatOf(source);
      let result;
      try {
        result = await Drupal.vale.lint({
          ...this.value,
          text,
          format,
        });
      } catch (e) {
        // The check failed, such as when the server was busy. The next
        // pause in typing tries again.
        result = { checked: false, alerts: [] };
      }
      if (run === this.run) {
        this.pending = false;
      }
      // A later run, more typing, or an editor that is gone makes this
      // result stale.
      if (
        run !== this.run ||
        version !== this.version ||
        !this.shown ||
        this.destroyed
      ) {
        return;
      }
      this.checked = result.checked !== false;
      // The text was not checked, not found clean. The marks stay as they
      // are, instead of being cleared.
      if (!this.checked) {
        return;
      }
      this.draw(result.alerts, text);
    }

    /**
     * Replaces the marks with those for some alerts.
     *
     * Vale gives where an alert is in the HTML. The model holds the text
     * without the tags, so each alert is found in the text of the HTML,
     * and then in the model's text.
     *
     * @param {Array<object>} alerts
     *   The alerts.
     * @param {string} html
     *   The data the alerts are for.
     */
    draw(alerts, html) {
      const { model } = this.editor;
      const { text, at } = ValeText.htmlText(html);
      const runs = [];
      let plain = '';
      Array.from(model.createRangeIn(model.document.getRoot()).getItems())
        .filter((item) => item.is('$textProxy'))
        .forEach((item) => {
          runs.push({ offset: plain.length, item });
          plain += item.data;
        });
      const map = ValeText.align(text, plain);
      const position = (offset, end) => {
        const found = runs.find(
          (r) =>
            r.offset <= offset &&
            (end
              ? offset <= r.offset + r.item.data.length
              : offset < r.offset + r.item.data.length),
        );
        return found
          ? model.createPositionAt(
              found.item.parent,
              found.item.startOffset + offset - found.offset,
            )
          : null;
      };

      this.draws += 1;
      const old = new Set(this.markers());
      const added = [];
      alerts.forEach((alert, n) => {
        const source = ValeText.offsetsOf(html, alert.line, [
          alert.start,
          alert.end,
        ]);
        if (!source) {
          return;
        }
        const inside = [];
        at.forEach((offset, i) => {
          if (offset >= source[0] && offset < source[1] && map[i] >= 0) {
            inside.push(i);
          }
        });
        if (inside.length === 0) {
          return;
        }
        const first = inside[0];
        const last = inside[inside.length - 1];
        const start = position(map[first], false);
        const end = position(map[last] + 1, true);
        const marked = plain.slice(map[first], map[last] + 1);
        // Skip an alert whose text the model does not hold as it is.
        if (
          !start ||
          !end ||
          marked.replace(/\s+/g, ' ') !==
            text.slice(first, last + 1).replace(/\s+/g, ' ')
        ) {
          return;
        }
        const range = model.createRange(start, end);
        // A finding that is still there keeps its mark, so its card stays
        // open and a rewrite it asked for can still be used.
        const same = Array.from(old).find((name) => {
          const known = this.found.get(name);
          return (
            known &&
            ['rule', 'level', 'message', 'link'].every(
              (key) => known.alert[key] === alert[key],
            ) &&
            model.markers.get(name).getRange().isEqual(range)
          );
        });
        if (same) {
          old.delete(same);
          return;
        }
        const name = `vale:${this.draws}:${n}`;
        this.found.set(name, { alert, text: marked });
        added.push({ name, range });
      });

      model.change((writer) => {
        old.forEach((name) => writer.removeMarker(name));
        added.forEach(({ name, range }) =>
          writer.addMarker(name, {
            range,
            usingOperation: false,
            affectsData: false,
          }),
        );
      });
      this.forget();
    }

    /**
     * Drops the alerts of markers that are gone.
     */
    forget() {
      const names = this.markers();
      Array.from(this.found.keys()).forEach((name) => {
        if (!names.includes(name)) {
          this.found.delete(name);
        }
      });
      // The card goes with the mark it explains.
      if (
        this.card &&
        this.card.isOpen() &&
        !Array.from(this.found.values()).some(
          (found) => found.alert === this.card.alert,
        )
      ) {
        this.byCaret = false;
        this.card.hide();
      }
    }

    /**
     * Removes each mark whose text an edit changed.
     *
     * What it pointed at is gone. The next lint marks the text again.
     */
    prune() {
      const { model } = this.editor;
      const changed = this.markers().filter((name) => {
        const marker = model.markers.get(name);
        const found = this.found.get(name);
        const range = marker.getRange();
        // Deleted text goes to the editor's graveyard, and its mark with it.
        return (
          !found ||
          range.root.rootName === '$graveyard' ||
          rangeText(range) !== found.text
        );
      });
      if (changed.length > 0) {
        model.change((writer) => {
          changed.forEach((name) => writer.removeMarker(name));
        });
      }
      // The editor drops a mark itself when all its text is deleted.
      this.forget();
      // A rewrite is of the whole sentence, so a card with actions closes
      // when any of the sentence changes. It opens again for the new one.
      if (this.card && this.card.hasActions()) {
        const range = this.sentenceRange(this.sentence.name);
        if (!range || this.htmlOf(range) !== this.sentence.html) {
          this.byCaret = false;
          this.card.hide();
        }
      }
    }

    /**
     * Removes every mark.
     */
    clear() {
      const names = this.markers();
      this.editor.model.change((writer) => {
        names.forEach((name) => writer.removeMarker(name));
      });
      this.forget();
      if (this.card) {
        this.card.hide();
      }
    }

    /**
     * {@inheritdoc}
     */
    destroy() {
      // A check that is waiting or running must not touch this editor.
      this.destroyed = true;
      const root = this.editor.editing.view.getDomRoot();
      if (root && this.onOver) {
        root.removeEventListener('mouseover', this.onOver);
        root.removeEventListener('mouseout', this.onOut);
      }
      if (this.card) {
        this.card.destroy();
      }
      super.destroy();
    }
  }

  // Drupal finds the plugin as valeFindings.ValeFindings.
  CKEditor5.valeFindings = { ValeFindings };
})(Drupal, CKEditor5, window.ValeText);
