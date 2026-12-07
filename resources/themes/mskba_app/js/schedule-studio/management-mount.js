import {createApp,h} from 'vue';
import ManagementStudio from './ManagementStudio.vue';
for(const root of document.querySelectorAll('[data-management-schedule-studio]')){
    try{
        const targets=JSON.parse(root.dataset.targets);
        if(!Array.isArray(targets)||!targets.length)continue;
        createApp({render:()=>h(ManagementStudio,{
            endpoint:root.dataset.endpoint,tariffEndpoint:root.dataset.tariffEndpoint,hoursEndpoint:root.dataset.hoursEndpoint,occupancyEndpoint:root.dataset.occupancyEndpoint,occupancyAuditEndpoint:root.dataset.occupancyAuditEndpoint,occupancyActivateEndpoint:root.dataset.occupancyActivateEndpoint,requestsEndpoint:root.dataset.requestsEndpoint,integrationEndpoint:root.dataset.integrationEndpoint,integrationApplyEndpoint:root.dataset.integrationApplyEndpoint,csrf:root.dataset.csrf,venueId:root.dataset.venueId,venueName:root.dataset.venueName,
            targets,today:root.dataset.today,
        })}).mount(root);
    }catch(error){console.warn('Schedule Studio unavailable',error);}
}
