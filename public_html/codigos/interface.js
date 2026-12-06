const tabs = document.querySelector('.tour-tabs');
const panels = [...document.querySelectorAll('.tour-panel')];
const buttons = [...tabs.querySelectorAll('button')];

function activate(index) {
  buttons.forEach((button, i) => {
    const selected = i === index;
    button.setAttribute('aria-selected', String(selected));
    button.tabIndex = selected ? 0 : -1;
    panels[i].hidden = !selected;
  });
}

tabs.setAttribute('role', 'tablist');
buttons.forEach((button, index) => {
  button.setAttribute('role', 'tab');
  panels[index].setAttribute('role', 'tabpanel');
  panels[index].setAttribute('aria-labelledby', button.id);
  button.addEventListener('click', () => activate(index));
  button.addEventListener('keydown', event => {
    const next = { ArrowLeft: (index + buttons.length - 1) % buttons.length,
      ArrowRight: (index + 1) % buttons.length, Home: 0, End: buttons.length - 1 }[event.key];
    if (next === undefined) return;
    event.preventDefault();
    activate(next);
    buttons[next].focus();
  });
});
tabs.hidden = false;
function showLinkedPanel() {
  const index = panels.findIndex(panel => '#' + panel.id === location.hash);
  if (index < 0) return false;
  activate(index);
  return true;
}
if (!showLinkedPanel()) activate(0);
window.addEventListener('hashchange', showLinkedPanel);
