const exponent=currency=>({BHD:3,JOD:3,KWD:3,JPY:0}[currency]??2);
export function formatExternalAmount(amount,currency){
    if(!Number.isSafeInteger(amount)||amount<0)return '';
    const e=exponent(currency),s=String(amount).padStart(e+1,'0');
    return e?s.slice(0,-e)+'.'+s.slice(-e):s;
}
export function parseExternalAmount(value,currency){
    if(!/^[A-Z]{3}$/.test(currency))throw new Error('Укажите валюту, например RUB.');
    const e=exponent(currency),v=value.trim().replace(',','.');
    if(!(e?new RegExp('^\\d+(?:\\.\\d{1,'+e+'})?$'):/^\d+$/).test(v))throw new Error('Некорректная стоимость.');
    const [whole,fraction='']=v.split('.'),n=Number(whole+fraction.padEnd(e,'0'));
    if(!Number.isSafeInteger(n)||n>999999999999)throw new Error('Сумма слишком велика.');
    return n;
}
