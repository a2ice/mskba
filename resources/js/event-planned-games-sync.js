// Mutations and list refresh are separate operations: a failed GET must never
// invite the user to repeat a successful POST/PUT/DELETE.
export function createPlannedGamesSync({mutate,load,replace,state}){
    let busy=false,stale=false;
    const publish=message=>state({busy,stale,message});
    async function reload(message){
        try{replace(await load());stale=false;publish(message);}
        catch{stale=true;publish('Изменения сохранены, но не удалось обновить список игр. Нажмите «Обновить список игр».');}
    }
    return {
        blocked:()=>busy||stale,
        async perform(url,method,value,message){
            if(busy||stale)throw Error('Сначала обновите список игр.');
            busy=true;publish('Сохраняем изменения…');
            let data;
            try{data=await mutate(url,method,value);await reload(message);return data;}
            catch(error){publish('');throw error;}
            finally{busy=false;publish(stale?'Изменения сохранены, но не удалось обновить список игр. Нажмите «Обновить список игр».':data?message:'');}
        },
        async refresh(){
            if(busy)return;
            busy=true;publish('Обновляем список игр…');
            try{await reload('Список игр обновлён.');}
            finally{busy=false;publish(stale?'Не удалось обновить список игр. Повторите попытку.':'Список игр обновлён.');}
        },
    };
}
