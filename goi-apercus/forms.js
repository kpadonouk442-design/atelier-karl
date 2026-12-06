const form = document.querySelector('form');
if (form) {
  const domain = new URLSearchParams(location.search).get('d');
  if (['0','1','2'].includes(domain)) form.elements.domaine.selectedIndex = Number(domain);
  const output = form.querySelector('output');
  form.addEventListener('input', () => {output.textContent = '';});
  form.addEventListener('submit', event => {
    event.preventDefault();
    const data = new FormData(form);
    output.textContent = ['Aperçu de votre candidature',data.get('domaine')+' · '+data.get('lieu'),data.get('besoin'),data.get('nom')+' · '+data.get('tel')+' · '+data.get('email')].join('\n');
  });
}
