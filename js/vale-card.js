/**
 * @file
 * The card that explains a finding, under its mark in a text editor.
 *
 * Adapted from the popover in lib/overlay/overlay.ts of the Vale browser
 * extension, https://github.com/vale-cli/vale-web, at commit
 * 4a0732a0cc8044e996936b638896b8261d9e6579. Changed to plain JavaScript,
 * styled by css/vale-findings.css, and cut down to the rule, the message and
 * the rule's link: the marks are advice, so the card offers no fixes of its
 * own. Another module can add actions to it through Drupal.vale.actions.
 *
 * MIT License
 *
 * Copyright (c) 2024 Joseph Kato
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 */

((Drupal, ValeText) => {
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
   * A card that shows one finding at a time.
   */
  class Card {
    /**
     * Constructs a Card, and adds it to the page.
     *
     * @param {HTMLElement} [container]
     *   The element to add it to, such as the page's main landmark, so a
     *   screen reader finds the card in the same part of the page as the
     *   editor. The body when not given.
     */
    constructor(container) {
      this.alert = null;
      // The context of the actions it shows.
      this.context = null;
      this.timer = null;
      this.pop = document.createElement('div');
      this.pop.className = 'vale-card';
      this.pop.hidden = true;
      this.pop.setAttribute('role', 'tooltip');
      // TRUE while an action keeps the card open, such as during a request.
      this.kept = false;
      // What Escape does when the focus is in the card. The editor sets it
      // to take the focus back.
      this.back = null;
      // The element the card is for, such as the editor's text. The card
      // stays open when the focus goes from the card back to it.
      this.home = null;
      // Clicking the card must not take the focus from the editor. A button
      // in it is still clicked.
      this.pop.addEventListener('mousedown', (event) => event.preventDefault());
      this.pop.addEventListener('mouseenter', () => this.cancelHide());
      this.pop.addEventListener('mouseleave', () => this.hideSoon());
      // The focus can leave the card by the Tab key, with no mouse to leave
      // it. The card is then hidden as it is when the mouse leaves.
      this.pop.addEventListener('focusout', (event) => {
        const next = event.relatedTarget;
        if (
          !this.pop.contains(next) &&
          !(this.home && this.home.contains(next))
        ) {
          this.hideSoon();
        }
      });
      this.pop.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && this.back) {
          // The key must not also close a dialog the editor is in.
          event.preventDefault();
          event.stopPropagation();
          this.back();
        }
      });
      (container || document.body).append(this.pop);
      // Where the mark was when the card was last placed, and how far the
      // page was scrolled then.
      this.rect = null;
      this.at = { x: 0, y: 0 };
      // An action can make the card taller after it is placed, as when a
      // rewrite shows. A card above its mark would then cover it, so the
      // card is placed again when its size changes.
      if (typeof ResizeObserver === 'function') {
        this.sized = new ResizeObserver(() => {
          if (this.isOpen() && this.rect) {
            // The page can scroll after the card is placed, as when the
            // focus moves in the card. The mark has moved by as much.
            this.place(
              new DOMRect(
                this.rect.left + this.at.x - window.scrollX,
                this.rect.top + this.at.y - window.scrollY,
                this.rect.width,
                this.rect.height,
              ),
            );
          }
        });
        this.sized.observe(this.pop);
      }
    }

    /**
     * Shows a finding under its mark.
     *
     * @param {object} alert
     *   The alert, in the shape meta.vale gives it.
     * @param {DOMRect} rect
     *   Where the mark is in the viewport.
     * @param {object} [context]
     *   What an action needs to work on the finding, as Drupal.vale.actions
     *   describes it. The card has no actions when not given.
     */
    show(alert, rect, context) {
      this.cancelHide();
      if (this.alert === alert && !this.pop.hidden) {
        // The same finding may have moved, as when text before it changes.
        this.place(rect);
        return;
      }
      // An action is at work, such as a request for a rewrite, or its
      // result shows. The card stays on its finding until the author is
      // done with it.
      if (this.kept && this.isOpen()) {
        return;
      }
      this.alert = alert;
      this.context = context || null;
      this.kept = false;
      this.pop.replaceChildren();
      this.pop.className = `vale-card vale-card--${alert.level}`;

      // The same icon, words and layout as a row of the list under a
      // text area.
      const head = document.createElement('div');
      head.className = 'vale-card__head';
      head.append(ValeText.icon(alert.level), levelLabel(alert.level));

      const message = document.createElement('div');
      message.className = 'vale-card__message';
      message.textContent = alert.message;

      const about = document.createElement('div');
      about.className = 'vale-card__about';
      const rule = document.createElement('code');
      rule.className = 'vale-card__rule';
      rule.textContent = alert.rule;
      about.append(rule);
      if (ValeText.isWebLink(alert.link)) {
        about.append(' ', ValeText.ruleLink(alert, 'vale-card__link'));
      }
      this.pop.append(head, message, about);

      // A card with buttons is a small dialog that does not take over the
      // page. With none, it stays a tooltip.
      const actions = context ? Drupal.vale.actionElements(alert, context) : [];
      if (actions.length > 0) {
        const group = document.createElement('div');
        group.className = 'vale-card__actions';
        group.append(...actions);
        this.pop.append(group);
        this.pop.setAttribute('role', 'dialog');
        this.pop.setAttribute('aria-label', Drupal.t('Vale finding'));
      } else {
        this.pop.setAttribute('role', 'tooltip');
        this.pop.removeAttribute('aria-label');
      }
      this.place(rect);
    }

    /**
     * Puts the card under the mark, or above it when there is no room.
     *
     * @param {DOMRect} rect
     *   Where the mark is in the viewport.
     */
    place(rect) {
      this.rect = rect;
      this.at = { x: window.scrollX, y: window.scrollY };
      this.pop.hidden = false;
      const width = this.pop.offsetWidth;
      const height = this.pop.offsetHeight;
      const left = Math.max(
        8,
        Math.min(rect.left, window.innerWidth - width - 8),
      );
      const below =
        rect.bottom + 6 + height <= window.innerHeight ||
        rect.top - 6 - height < 0;
      const top = below ? rect.bottom + 6 : rect.top - 6 - height;
      // The card is placed from the element its position is worked out
      // from, which is the page unless an element around it is positioned.
      const parent = this.pop.offsetParent;
      const paged =
        !parent ||
        parent === document.body ||
        parent === document.documentElement;
      const base = paged
        ? { left: -window.scrollX, top: -window.scrollY }
        : parent.getBoundingClientRect();
      const scrolled = paged
        ? { left: 0, top: 0 }
        : { left: parent.scrollLeft, top: parent.scrollTop };
      this.pop.style.left = `${left - base.left + scrolled.left}px`;
      this.pop.style.top = `${top - base.top + scrolled.top}px`;
    }

    /**
     * Tells whether the card is showing.
     *
     * @return {boolean}
     *   TRUE when it is.
     */
    isOpen() {
      return !this.pop.hidden;
    }

    /**
     * Tells whether the card has a button the author can use.
     *
     * @return {boolean}
     *   TRUE when it is showing and has one.
     */
    hasActions() {
      return this.isOpen() && this.pop.querySelector('button') !== null;
    }

    /**
     * Moves the focus to the card's first button, for keyboard users.
     *
     * @return {boolean}
     *   TRUE when a button took the focus.
     */
    focus() {
      const button = this.isOpen()
        ? this.pop.querySelector('button:not([disabled]):not([hidden])')
        : null;
      if (button) {
        button.focus();
      }
      return Boolean(button);
    }

    /**
     * Keeps the card open, or stops keeping it open.
     *
     * An action keeps it open while its request runs and its result shows.
     *
     * @param {boolean} on
     *   TRUE to keep it open.
     */
    keep(on) {
      this.kept = Boolean(on);
      if (this.kept) {
        this.cancelHide();
      }
    }

    /**
     * Hides the card after a moment, so the pointer can move onto it.
     */
    hideSoon() {
      this.cancelHide();
      this.timer = window.setTimeout(() => this.leave(), 250);
    }

    /**
     * Hides the card, unless the author is using it.
     *
     * It stays while an action keeps it open, and while the focus is in it.
     */
    leave() {
      if (this.kept || this.pop.contains(document.activeElement)) {
        this.cancelHide();
        return;
      }
      this.hide();
    }

    /**
     * Keeps the card open.
     */
    cancelHide() {
      if (this.timer) {
        window.clearTimeout(this.timer);
      }
      this.timer = null;
    }

    /**
     * Hides the card.
     */
    hide() {
      this.cancelHide();
      this.pop.hidden = true;
      this.alert = null;
      this.context = null;
      this.kept = false;
    }

    /**
     * Removes the card from the page.
     */
    destroy() {
      this.hide();
      if (this.sized) {
        this.sized.disconnect();
      }
      this.pop.remove();
    }
  }

  Drupal.vale = Drupal.vale || {};

  /**
   * The card a text editor plugin shows a finding in.
   *
   * @type {Function}
   */
  Drupal.vale.Card = Card;
})(Drupal, window.ValeText);
