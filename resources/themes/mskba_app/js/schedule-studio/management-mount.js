import {createApp,h} from 'vue';
import ManagementStudio from './ManagementStudio.vue';
import {readScheduleFocus} from './context-focus.js';
for(const root of document.querySelectorAll('[data-management-schedule-studio]')){
    try{
        const targets=JSON.parse(root.dataset.targets);
        if(!Array.isArray(targets)||!targets.length)continue;
        createApp({render:()=>h(ManagementStudio,{
            endpoint:root.dataset.endpoint,tariffEndpoint:root.dataset.tariffEndpoint,hoursEndpoint:root.dataset.hoursEndpoint,occupancyEndpoint:root.dataset.occupancyEndpoint,requestsEndpoint:root.dataset.requestsEndpoint,externalRentalsEndpoint:root.dataset.externalRentalsEndpoint,renterSearchEndpoint:root.dataset.renterSearchEndpoint,integrationEndpoint:root.dataset.integrationEndpoint,integrationApplyEndpoint:root.dataset.integrationApplyEndpoint,csrf:root.dataset.csrf,venueId:root.dataset.venueId,venueName:root.dataset.venueName,
            targets,today:root.dataset.today,initialField:root.dataset.initialField,autoLoad:root.dataset.autoLoad==='1',initialFocus:readScheduleFocus(location.search,targets),
        })}).mount(root);
    }catch(error){console.warn('Schedule Studio unavailable',error);}
}
