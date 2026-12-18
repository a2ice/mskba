// Use the workshop's actual artwork, including its type, trim, placements and back.
import {createApp, h} from 'vue';
import UniformKitPreview from './uniforms/UniformKitPreview.vue';

async function inlineLogo(url, signal) {
    if (!url || new URL(url, location.href).origin !== location.origin) return '';
    const response = await fetch(url, {signal});
    if (!response.ok) return '';
    const blob = await response.blob();
    if (!/^image\/(png|webp|jpeg)$/i.test(blob.type)) return '';
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result);
        reader.onerror = reject;
        reader.readAsDataURL(blob);
    });
}

async function artwork(props, view) {
    const holder = document.createElement('div');
    const app = createApp({render: () => h(UniformKitPreview, {...props, view})});
    app.mount(holder);
    try {
        const svg = holder.querySelector('svg');
        svg.style.setProperty('--kit-primary', props.primary);
        svg.style.setProperty('--kit-trim', props.secondary || props.primary);
        svg.setAttribute('width', '660');
        svg.setAttribute('height', '1520');
        const image = new Image();
        image.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(new XMLSerializer().serializeToString(svg));
        await image.decode();
        return image;
    } finally {
        app.unmount();
    }
}

export async function courtUniform(url, signal, numberOverride=null,numberMode='auto') {
    const response = await fetch(url, {signal, headers:{Accept:'application/json'}});
    if (!response.ok) return null;
    const {design, team, player_number} = await response.json();
    if (!design) return null;
    const props = {};
    for (const [key,value] of Object.entries(design)) {
        if (value != null) props[key.replace(/_([a-z])/g, (_,c)=>c.toUpperCase())] = value;
    }
    props.primary = design.primary_color;
    props.secondary = design.secondary_color || '';
    props.number = numberOverride ?? (team ? player_number : design.jersey_number);
    props.numberEnabled = numberOverride != null || (design.number_enabled && props.number != null);
    props.hideCourtJerseyNumber = numberMode==='hide' || numberMode==='show';
    props.logo = await inlineLogo(design.logo_url, signal).catch(()=>'');
    const [front, back] = await Promise.all(['front','rear'].map(view=>artwork(props,view)));
    return {front, back, primary:props.primary, trim:props.secondary || props.primary, numberEnabled:!!props.numberEnabled&&!props.hideCourtJerseyNumber, number:props.number};
}
